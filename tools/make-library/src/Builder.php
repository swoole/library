<?php

namespace SwooleLibrary;

class Builder
{
    protected $checkFileChange;
    protected $librarySrcDir;
    protected $files;
    /** @var string[] Path prefixes that are loaded by the library's autoloader, not compiled into the extension. */
    protected $ignore = [];
    protected $srcPath;
    protected $stripComments = true;
    protected $symbolPrefix;
    protected $outputFile;

    const PHP_TAG = '<?php';
    const NAME_REGX = '#^[a-z0-9_\-]+$#i';

    function __construct($librarySrcDir)
    {
        $this->librarySrcDir = realpath($librarySrcDir);
        if (!$this->librarySrcDir or !is_dir($this->librarySrcDir)) {
            throw new Exception("The LibrarySrcDir is not exists", 1);
        }
        $manifestFile = $this->librarySrcDir . '/embedded_manifest.php';
        if (!is_file($manifestFile)) {
            throw new Exception("The embedded_manifest.php file [$manifestFile] not found in LibrarySrcDir", 2);
        }
        $cfg = require $manifestFile;
        if (empty($cfg['files'])) {
            throw new Exception("The library files must be not empty", 3);
        }
        $this->files = $cfg['files'];
        if (!empty($cfg['ignore'])) {
            if (!is_array($cfg['ignore'])) {
                throw new Exception("The library ignore config must be an array", 6);
            }
            foreach ($cfg['ignore'] as $path) {
                // Normalize to a src-relative path prefix: unify separators, drop empty and "."
                // segments, and resolve "..". e.g. "./core/Grpc/" and "core\Grpc" -> "core/Grpc".
                $segments = explode('/', str_replace('\\', '/', (string) $path));
                $normalized = [];
                foreach ($segments as $segment) {
                    if ($segment === '' || $segment === '.') {
                        continue;
                    }
                    if ($segment === '..') {
                        array_pop($normalized);
                        continue;
                    }
                    $normalized[] = $segment;
                }
                if ($normalized !== []) {
                    $this->ignore[] = implode('/', $normalized);
                }
            }
        }
        if (empty($cfg['name'])) {
            throw new Exception("The library name must be not empty", 4);
        }
        if (!preg_match(self::NAME_REGX, $cfg['name'])) {
            throw new Exception("The library name must be matched with `" . self::NAME_REGX . "`", 5);
        }
        $this->symbolPrefix = str_replace('-', '_', $cfg['name']);
        $this->srcPath = "@{$cfg['name']}/library";
        if (empty($cfg['output'])) {
            throw new Exception("The library output header file must be not empty", 4);
        }
        $this->outputFile = $cfg['output'];
        $this->checkFileChange = !empty($cfg['checkFileChange']);
        $this->stripComments = !empty($cfg['stripComments']);
    }

    protected function scanFiles(): array
    {
        $files = [];

        $file_spl_objects = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->librarySrcDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($file_spl_objects as $full_file_name => $file_spl_object) {
            $files[] = str_replace('\\', '/', substr($full_file_name, strlen($this->librarySrcDir) + 1));
        }

        return $files;
    }

    /**
     * Whether a scanned src-relative path is covered by an "ignore" prefix. Ignored modules are
     * loaded by the library's own autoloader (e.g. Composer PSR-4) instead of being compiled into
     * the extension header, so they are excluded from the "not loaded" check. A prefix matches the
     * file itself or anything below it as a directory, but never a sibling with a shared prefix:
     * "core/Grpc" matches "core/Grpc/Client.php", not "core/GrpcExtra.php".
     */
    protected function isIgnored(string $file): bool
    {
        $file = str_replace('\\', '/', $file);
        foreach ($this->ignore as $prefix) {
            if ($file === $prefix || str_starts_with($file, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Files present under src/ that are neither declared in "files" nor intentionally ignored.
     * Kept as a separate method so it can be unit-tested without running the full generator.
     */
    public function getUnloadedFiles(): array
    {
        // These two are part of the build machinery, not the library payload.
        $ignore_files = ['vendor_init.php', 'embedded_manifest.php'];

        $diff_files = array_diff($this->scanFiles(), $this->files);
        foreach ($diff_files as $k => $f) {
            if (in_array($f, $ignore_files, true) || $this->isIgnored($f)) {
                unset($diff_files[$k]);
            }
        }

        return array_values($diff_files);
    }

    protected function removeComments(string $code): string
    {
        $newCode = '';
        $commentTokens = [T_COMMENT];

        if (defined('T_DOC_COMMENT')) {
            $commentTokens[] = T_DOC_COMMENT;
        }

        if (defined('T_ML_COMMENT')) {
            $commentTokens[] = T_ML_COMMENT;
        }

        $tokens = token_get_all($code);
        foreach ($tokens as $token) {
            if (is_array($token)) {
                if (in_array($token[0], $commentTokens)) {
                    continue;
                }
                $token = $token[1];
            }
            $newCode .= $token;
        }

        return $newCode;
    }

    public function make()
    {
        if ($this->checkFileChange) {
            [$status, $changes] = $this->runCommand(['git', 'status', '--porcelain', '--untracked-files=all']);
            if ($status !== 0) {
                swoole_error('Unable to check library changes: ' . trim($changes));
            }
            if (trim($changes) !== '') {
                swoole_error('Uncommitted files in [' . $this->librarySrcDir . ']', rtrim($changes));
            }
        }

        [$status, $output] = $this->runCommand(['git', 'rev-parse', 'HEAD']);
        $commit_id = trim($output);
        if ($status !== 0 || !preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $commit_id)) {
            swoole_error('Unable to get commit id of library in [' . $this->librarySrcDir . ']');
        }

        $diff_files = $this->getUnloadedFiles();
        if (!empty($diff_files)) {
            swoole_error('Some files are not loaded: ', ...$diff_files);
        }

        foreach ($this->files as $file) {
            if (!file_exists($this->librarySrcDir . '/' . $file)) {
                swoole_error("Unable to find source file [{$file}]");
            }
        }

        $source_str = $eval_str = '';
        $symbols = [];
        foreach ($this->files as $file) {
            $php_file = $this->librarySrcDir . '/' . $file;
            [$status, $output] = $this->runCommand([PHP_BINARY, '-n', '-l', $php_file]);
            if ($status !== 0) {
                swoole_error("Syntax error in file [{$php_file}]");
            } else {
                swoole_ok("Syntax correct in [{$file}]");
            }
            $code = file_get_contents($php_file);
            if ($code === false) {
                swoole_error("Can not read file [{$file}]");
            }
            if (strpos($code, self::PHP_TAG) !== 0) {
                swoole_error("File [{$file}] must start with \"<?php\"");
            }
            if ($this->stripComments) {
                $code = $this->removeComments($code);
            }
            $name = unCamelize(str_replace(['/', '.php'], ['_', ''], $file));
            $symbol = "{$this->symbolPrefix}_library_source_{$name}";
            if (!preg_match('/^[a-z_][a-z0-9_]*$/iD', $symbol)) {
                swoole_error("Invalid C symbol [{$symbol}] for source [{$file}]");
            }
            if (isset($symbols[$symbol])) {
                swoole_error("C symbol collision [{$symbol}] between [{$symbols[$symbol]}] and [{$file}]");
            }
            $symbols[$symbol] = $file;
            // keep line breaks to align line numbers
            $code = rtrim(substr($code, strlen(self::PHP_TAG)));
            $code = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', "\\n\"\n\""], $code);
            $code = implode("\n" . space(4), explode("\n", $code));
            $filename = "{$this->srcPath}/{$file}";
            $source_str .= "static const char* {$this->symbolPrefix}_library_source_{$name} =\n" . space(4) . "\"{$code}\\n\";\n\n";
            $eval_str .= space(4) . "_eval({$this->symbolPrefix}_library_source_{$name}, \"{$filename}\");\n";
        }
        $source_str = rtrim($source_str);
        $eval_str = rtrim($eval_str);

        global $argv;
        $generator = basename($argv[0]);
        $content = <<<CODE
/**
 * -----------------------------------------------------------------------
 * Generated by {$generator}, Please DO NOT modify!
  +----------------------------------------------------------------------+
  | Swoole                                                               |
  +----------------------------------------------------------------------+
  | This source file is subject to version 2.0 of the Apache license,    |
  | that is bundled with this package in the file LICENSE, and is        |
  | available through the world-wide-web at the following url:           |
  | http://www.apache.org/licenses/LICENSE-2.0.html                      |
  | If you did not receive a copy of the Apache2.0 license and are unable|
  | to obtain it through the world-wide-web, please send a note to       |
  | license@swoole.com so we can mail you a copy immediately.            |
  +----------------------------------------------------------------------+
 */

/* \$Id: {$commit_id} */

#ifndef SWOOLE_LIBRARY_H
#define SWOOLE_LIBRARY_H

#include "zend_exceptions.h"
#include "zend_observer.h"

// Match a top-level code execution frame, including lazy loading from an existing PHP scope.
// Invoke the engine for this frame directly: changing zend_execute_ex would affect other VMs
// already executing PHP while a new Swoole thread is still inside request startup.
static inline void _execute_library(zend_op_array *op_array, zval *retval) {
    if (UNEXPECTED(EG(exception))) {
        return;
    }
    auto *previous = EG(current_execute_data);
    auto *object = zend_get_this_object(previous);
    uint32_t flags = ZEND_CALL_TOP_CODE | ZEND_CALL_HAS_SYMBOL_TABLE;
    if (object) {
        flags |= ZEND_CALL_HAS_THIS;
    }
    void *scope = object ? static_cast<void *>(object) : static_cast<void *>(zend_get_called_scope(previous));
    auto *frame = zend_vm_stack_push_call_frame(flags, reinterpret_cast<zend_function *>(op_array), 0, scope);
    frame->symbol_table = previous ? zend_rebuild_symbol_table() : &EG(symbol_table);
    zend_init_code_execute_data(frame, op_array, retval);
    ZEND_OBSERVER_FCALL_BEGIN(frame);
    execute_ex(frame);
    zend_vm_stack_free_call_frame(frame);
}

static inline zend_bool _eval(const char *code, const char *filename) {
    if (UNEXPECTED(EG(exception))) {
        zend_exception_error(EG(exception), E_ERROR);
        return false;
    }
    auto *source = zend_string_init(code, strlen(code), false);
    const auto compiler_options = CG(compiler_options);
    zend_op_array *op_array;
    CG(compiler_options) = ZEND_COMPILE_DEFAULT_FOR_EVAL;
    // Keep the installed compiler hook, but never replace its process-global function pointer.
    // Compiler options and executor globals belong to this request's Zend VM in a ZTS build.
    zend_try {
        op_array = zend_compile_string(source, filename, ZEND_COMPILE_POSITION_AFTER_OPEN_TAG);
    }
    zend_catch {
        CG(compiler_options) = compiler_options;
        zend_string_release(source);
        zend_bailout();
    }
    zend_end_try();
    CG(compiler_options) = compiler_options;
    zend_string_release(source);
    if (UNEXPECTED(!op_array)) {
        return false;
    }
    // Embedded library code is trusted extension code. Preserve its existing non-eval type
    // without installing a compiler wrapper visible to unrelated eval() calls in other threads.
    op_array->type = ZEND_USER_FUNCTION;
    op_array->scope = zend_get_executed_scope();
    const auto no_extensions = EG(no_extensions);
    EG(no_extensions) = 1;
    bool bailed_out = false;
    zend_try {
        zval retval;
        ZVAL_UNDEF(&retval);
        _execute_library(op_array, &retval);
        zval_ptr_dtor(&retval);
        zend_destroy_static_vars(op_array);
    }
    zend_catch {
        bailed_out = true;
    }
    zend_end_try();
    EG(no_extensions) = no_extensions;
    destroy_op_array(op_array);
    efree(op_array);
    // Zend bailout skips C++ destructors; all owned state above must be released explicitly.
    if (UNEXPECTED(bailed_out)) {
        zend_bailout();
    }
    return true;
}

#endif

{$source_str}

void php_{$this->symbolPrefix}_load_library(void)
{
{$eval_str}
}

CODE;

        // C++14 expands trigraphs even inside string literals. The C escape preserves the PHP bytes.
        $content = preg_replace_callback('/\?\?(?=[=\/\'()!<>-])/', static fn () => '?\\?', $content);
        if (file_put_contents($this->outputFile, $content) != strlen($content)) {
            swoole_error('Can not write source codes to ' . $this->outputFile);
        }
        swoole_success("Generated swoole php library successfully!");
    }

    /** Run without a shell so paths, quotes and command substitutions remain literal arguments. */
    protected function runCommand(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes, $this->librarySrcDir);
        if (!is_resource($process)) {
            throw new Exception('Unable to start command [' . $command[0] . ']');
        }
        try {
            $output = stream_get_contents($pipes[1]);
        } finally {
            fclose($pipes[1]);
        }
        return [proc_close($process), $output];
    }
}
