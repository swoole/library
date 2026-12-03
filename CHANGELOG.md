## 6.3

### 6.3.0 (unreleased)

This release includes all the changes of Swoole Library 6.2.4 (see below), plus:

Backward-incompatible changes:

* Library generation with `checkFileChange` now rejects staged, unstaged and untracked changes. Use `php tools/build-library.php dev` when generating from a working tree under development.
* Remote object servers require a nonempty `api_key`; configure the same key on clients. The default daemon manages a private key automatically and requires its directory to be owned by the current user without group/other write permission. Restart existing daemons when upgrading.
* Remote object RPC accepts serialized `RemoteObject` references only. Create business objects on the server and pass their references instead of serializing local objects into arguments.
* The admin listener requires `access_name:access_secret@host:port`, no longer advertises wildcard CORS, and exposes only initialized public static properties.
* Process managers reject nonpositive batch sizes, starts without workers, reentrant starts and configuration changes while running.
* The curl hook follows PHP 8 handle lifetime: `curl_close()` leaves the handle usable; drop references to release its resources. Unknown option numbers passed to `curl_setopt()` raise `ValueError`, while native options the hook cannot implement return `false` with cURL error 48.
* The mail hook uses the native parameter names `additional_headers` and `additional_params`; named calls using the old `headers` name must be updated. Headers may be a string or array, and the fifth argument is forwarded.
* Emulated socket `MSG_DONTWAIT` operations report their 1 ms timeout behavior with a warning. These calls can suspend and return `ETIMEDOUT`; unsupported receive flags are explicitly rejected.
* PDO and mysqli proxies report connection loss without automatically replaying the failed call. A later explicit call reconnects. Opt in with `PDOConfig::withRetryOnLostConnection(true)`, `MysqliConfig::withRetryOnLostConnection(true)`, or `setRetryOnLostConnection(true)` on a standalone proxy only when the work can safely be repeated. A server may have committed a write before its response was lost; transaction failures are never replayed.
* `ConnectionPool` requires a positive size and distinct connection objects. Duplicate and foreign returns throw. `put(null)` requires one identifiable borrowed or lost connection; use `discard($connection)` with multiple borrowers.
* `RedisPool::put()` sends `UNWATCH` and restores the configured database, in addition to discarding MULTI/pipeline state. Redis ACL users of the pool need permission for those commands.
* Dropped support for Swoole below 6.3.
* FastCGI is now a Composer-only component and is no longer packed into the Swoole extension; `\Swoole\FastCGI` and `\Swoole\Coroutine\FastCGI` are loaded through the Composer autoloader, and the `Co\FastCGI\*` short-name aliases are removed.
* The default remote object server now allows only the functions and classes the Swoole library uses: `mail`, `checkdnsrr`, `swoole_real_getmxrr`, `swoole_real_dns_get_record`, `gethostbyaddr` and `MongoDB\Client`. Applications that call their own functions or create their own classes through `swoole_get_default_remote_object_client()` must declare them with `swoole_library_set_option('default_remote_object_server_options', ['allowed_functions' => [...], 'allowed_classes' => [...]])`, or pass empty arrays to allow all.
* `$array[] = $value` on a `\Swoole\ArrayObject` appends the value, as `$array[null] = $value` does now. Both used to write to the empty-string key.
* `\Swoole\ArrayObject::unserialize()` disables object instantiation by default. Pass an explicit class list as its second argument to restore trusted objects, or `true` to allow all classes. The `Serializable` interface remains supported for legacy payloads.
* `\Swoole\ArrayObject::rewind()` and `next()` now return `void`, following the `Iterator` interface. String wrapper methods now declare their return types.
* `\Swoole\StringObject::append()` returns a new object without modifying the original string.
* HTTP helpers reject unknown `http_client_driver` options. Use `null` or `'http_client'` for the default driver, `'curl'` or `'stream'`.
* `\Swoole\Coroutine\Server::start()` rejects concurrent calls and calls after the server has stopped. `\Swoole\Coroutine\Http2\MultiplexClient::send()` is disabled; use `request()`.
* `\Swoole\Database\PDOPool::put()` and `\Swoole\Database\MysqliPool::put()` roll back a transaction left open on the connection, restore autocommit, and replace a connection that cannot be cleaned. The mysqli pool does not see a transaction started with `query('START TRANSACTION')`.
* `\Swoole\Database\PDOProxy::inTransaction()` reports the transaction the driver reports after the last call, so it sees one started by hand, e.g. with `exec('BEGIN')`, and no longer reports one ended with `exec('COMMIT')` or by an implicit commit. The protected property `$inTransaction` is removed.
* `\Swoole\Database\RedisPool::put()` brings a connection left in MULTI or pipeline mode back to the normal mode, discarding the queued commands, and replaces a connection that cannot be brought back.
* The coroutine curl handler throws a `\Swoole\Curl\Exception` instead of sending a password when `CURLOPT_HTTPAUTH` or `CURLOPT_PROXYAUTH` excludes `CURLAUTH_BASIC`, the only way it can authenticate. It sent the password the basic way regardless.
* The database proxies use the parameter names of PHP's own methods, so a call that passes the old names by name fails: `bindParam()`, `bindColumn()` and `bindValue()` of `\Swoole\Database\PDOStatementProxy`, `attr_set()` of `\Swoole\Database\MysqliStatementProxy` and `change_user()` of `\Swoole\Database\MysqliProxy`.
* Parameters that had no type now have one, so an argument of another type fails with a `TypeError`, e.g. in `\Swoole\NameResolver::__construct()`, `\Swoole\FastCGI\HttpRequest::withQuery()`, `\Swoole\ArrayObject::map()`, `\Swoole\Thread\Runnable::__construct()` and `swoole_curl_setopt_array()`.
* `nikic/php-parser` is now suggested, not required. `\Swoole\Thread\Pool` needs it unless `withClassDefinitionFile()` is used.
* Return values of functions that replace native ones when they are hooked now match the native functions:
  * `\Swoole\Curl\Handler::getContent()` and `swoole_curl_multi_getcontent()` return `null` instead of `false` before transfer content is available, and `\Swoole\Curl\Handler::reset()` returns `true` on success while `swoole_curl_reset()` returns nothing.
  * `swoole_socket_create()` and `swoole_socket_create_listen()` return `false` with a warning instead of throwing, and `swoole_socket_recv()` sets its buffer to `null` instead of `false` on failure.
  * `swoole_exec()` returns `''` instead of `false` for a command without output, keeps spaces at the end of a line, and replaces an `$output` that is not an array. `swoole_shell_exec()` returns `false` instead of `null` when the command cannot be run.
* `\Swoole\Coroutine\FastCGI\Proxy` no longer sends PHP source, backup copies or hidden files as static files. `file.PHP` is passed to PHP-FPM, and backup or hidden files are rejected with 403.

Added:

* Process managers provide `shutdown()` to stop an active pool; it returns `false` when the manager is not running.
* `ConnectionPool` accepts an optional fourth constructor argument to dispose of closed/discarded connections. `close()` drains idle connections and releases active connections when they are returned; mysqli and Redis pools explicitly close their native connections. PDO pools release their references; external statements and persistent connections may retain native sessions.
* `Swoole\Coroutine\batch()` and `map()` accept an optional final `$completed` output argument. It is `false` if the wait timed out or was canceled; partial results and tasks continuing in the background retain their existing behavior.
* `\Swoole\Grpc` provides a coroutine gRPC client, with Etcd and Helloworld examples and generated clients under `examples/grpc`. It is a Composer-only component and is not packed into the Swoole extension.
* `\Swoole\Grpc` gains a standard status model (`Status\StatusCode`, `Status`, `RpcException`), an idiomatic `Result`/`invokeUnary()` entry point, `CallOptions` for deadlines (`grpc-timeout`), gzip compression and `-bin` metadata, client interceptors (including a retry interceptor), and feature-detecting trailers extraction. All additions are opt-in; generated stubs keep returning `[reply, status, response]`.
* `\Swoole\Grpc\StreamingCall` gains cross-DATA-frame message reassembly, a message `Iterator`, status/trailers introspection, `recvResult()` and local `cancel()`. `recv()` returns one reassembled gRPC message; `send()`, `push()` and `end()` are unchanged.
* `\Swoole\Grpc\Client` gains opt-in connection resilience: idle keepalive PINGs, exponential-backoff reconnect (rebuilding the transport), and multi-endpoint connection-level failover. All off by default, so existing clients keep their original single-connect behaviour.
* `examples/grpc/Etcd` adds an example-level etcd v3 facade (jetcd/clientv3 style): a shared-connection `Client`, fluent `Txn`, a reconnecting `Watcher` with revision resumption, and background-lease `Lease` keepalive. It requires the generated stubs and google/protobuf and is not part of the production package.
* `\Swoole\MongoDB\Client` is now available when the library is installed through Composer.
* The admin server reports memory and CPU usage on macOS, where `shell_exec()` is enabled.
* The coroutine curl handler tries the addresses of a `CURLOPT_RESOLVE` entry, `HOST:PORT:ADDRESS[,ADDRESS]...`, in turn until one can be connected to, within `CURLOPT_CONNECTTIMEOUT` for all of them, as libcurl does. It used the first one only. A `CURLOPT_PREREQFUNCTION` callback runs once for each address tried.
* `\Swoole\ConnectionPool::withConnection()` runs a callback with a connection from the pool and puts the connection back afterwards, also when the callback throws, so that no connection is lost to an exception.
* `\Swoole\Coroutine\FastCGI\Proxy::withConnectionPool()` keeps connections to the FastCGI server open for reuse. Off by default. A request that finds its connection closed by the server is sent again only when its method is idempotent, e.g. GET but not POST.
* `\Swoole\Coroutine\FastCGI\Client::isConnected()` tells whether the client holds a connection kept open by an earlier request.
* `\Swoole\Debugger\RemoteShell` is the remote shell previously published as `swoole/debugger`. `RemoteShell::listen($server)` opens it on `127.0.0.1:9599`. It is a Composer-only component and is not packed into the Swoole extension. Bind it to a local address. `exec` evaluates PHP in the selected worker, prints an expression's value, and keeps the variables it assigns there until `reset`. `print` reads those, then globals.
* `\Swoole\Proxy` is the reverse proxy previously published as the proxy-server scripts. It is a Composer-only component and is not packed into the Swoole extension. `TcpProxy` and `HttpProxy` are the coroutine proxies, and `AsyncTcpProxy` is the event-driven TCP proxy on `\Swoole\Async\Client`. The listening servers are started by the scripts in `examples/proxy`. Bind them to a local address. A backend that cannot be reached is closed, or answered with 502 for HTTP, and the TCP proxies do not write an error string into the byte stream. `HttpProxy` reuses backend connections through a bounded pool and retries a request of an idempotent method once when the backend has closed the connection.
* `\Swoole\Kafka` is the Kafka client previously published as `longlang/phpkafka`. It is a Composer-only component and is not packed into the Swoole extension. `Producer` and `Consumer` cover producing and consuming; the protocol classes cover the Kafka APIs. The scripts in `examples/kafka` are the executables. LZ4 record batches need `exussum12/xxhash`, and `StickyAssignor` needs `chdemko/sorted-collections`.
* `\Swoole\Kafka` SASL mechanisms authenticate themselves. `ScramSha512Sasl` connects with SCRAM-SHA-512. `AwsMskIamSasl` connects to Amazon MSK with IAM and needs `aws/aws-sdk-php`.
* `\Swoole\Kafka\Consumer\ConsumerConfig::setAutoOffsetReset()` chooses `earliest` or `latest` when a group has no offset, or the committed offset is outside the log. The default is `earliest`. `setTopicPattern()` subscribes to topic names that match a regular expression. `setAssignedPartitions()` reads the given partitions without joining a group.

Changed:

* `Swoole\Http\Status` adds `EARLY_HINTS`, `IM_A_TEAPOT`, `TOO_EARLY` and modern names for 408/413/414/416/422, preserving legacy numeric aliases. Reason phrases use `Content Too Large`, `URI Too Long`, `Range Not Satisfiable`, `Unprocessable Content` and `Too Early`; the old `UNORDERED_COLLECTION` name is deprecated. The teapot name is a compatibility convention for the reserved 418 code.
* The library header generator (`make-library`) is now vendored under `tools/make-library/` and run through `tools/build-library.php`. The Build Swoole workflow invokes it directly and no longer installs the pinned `swoole/make-library` release from Packagist, so the generator stays in sync with `src/embedded_manifest.php` in this repository.
* Under Composer, `src/vendor_init.php` is now the only `autoload.files` entry and loads the other files itself.
* `ext-posix` is now suggested, not required, so that Composer installs the library on Windows. Only the default remote object server needs it.
* Modernized the codebase for PHP 8.2+.
* `\Swoole\Coroutine\Server` no longer stops on an accept error that concerns one incoming connection only, such as `ECONNABORTED`, and raises a warning when such errors keep coming.
* FastCGI: a request body is encoded in linear instead of quadratic time, and stream records are no longer decoded twice.

Deprecated:

* `\Swoole\Constant::OPTION_SOCKET_DONTWAIT`. Swoole removed the option in 6.1.0, and the constant will be removed in Swoole 6.4 or later.

Removed:

* `swoole_table()`. Use `\Swoole\Table` directly to define columns and create tables.
* `composer-embedded.json`: the main `composer.json` autoloader now works with `swoole.enable_library=On`, so a second autoload configuration for the embedded-library tests is no longer needed.
* The fallback definition of `CURLOPT_RESOLVE`, which PHP always defines.

Fixed:

* The library generator treats paths as literal command arguments, rejects colliding or invalid C symbols, and escapes C++14 trigraphs through both entry points.
* Remote object RPC dispatches only protocol routes, compares API keys in constant time, and blocks object injection in arguments and responses. Default daemon scripts and keys use private file permissions; keys are excluded from verbose option logs.
* Thread pools tolerate shutdown before start, wake the manager on shutdown, ignore invalid completion indexes, and release startup state after runner creation fails.
* Service discovery removes timed-out or canceled waiters promptly and evicts the least recently used cached service. Repeated registration stops are harmless, and concurrent deregistration waits for completion without polling.
* Remote object destructors contain all release failures. Process managers release completed pools, and admin listeners avoid retaining their server through request callbacks. Server stats write failures and unavailable CPU data are handled explicitly.
* The curl hook preserves repeated request headers and strips all custom Authorization/Cookie fields on cross-origin redirects. `CURLOPT_RESOLVE` retains non-default ports in Host headers.
* Curl transfer info exposes `effective_method` and microsecond timing fields, excludes private data from the full info array, and returns `false` for unknown selectors or invalid integer-info fields. Private data and application-connect seconds remain available through their individual selectors. Reset caches its default properties, redirect iterations clear stale proxy options, and the internal write callback uses a weak reference so it cannot retain its handle.
* DNS hooks forward the native `raw` argument. MX and DNS output parameters accept uninitialized or previously non-array variables; MX aliases preserve optional outputs and no longer depend on an unreachable argument-count branch.
* Socket send/sendto/recvfrom hooks accept `MSG_DONTWAIT` with the documented coroutine timeout emulation; sendto restores its original timeout after the call. Datagram truncation consumes one complete datagram, preserving existing semantics.
* Lost-connection detection uses SQLSTATE and driver error codes, matches specific diagnostics without case sensitivity, and keeps authentication, SQL, constraint and serialization errors out of the transport retry path.
* `RedisPool` authenticates with password `'0'`; failed cleaning or replacement preserves the pool's capacity for later recovery.
* mysqli `close()` and statement `close()` are not retried. Statement re-preparation preserves queries of `'0'` and `''`, and proxy calls preserve native warnings. Remembered `change_user()` passwords use `SensitiveParameterValue` to redact debug output; this is not memory encryption.
* `PDOPool` rejects DSN separators and NULs in connection components, quotes PostgreSQL values and validates Oracle Easy Connect fields. `PDOConfig::hasUnixSocket()` recognizes the path `'0'`. PDO statement binding methods declare native-compatible parameter types and preserve references across reconnects.
* `\Swoole\Coroutine\Barrier` honors positive timeouts below a millisecond and no longer keeps stale coroutine cancellation state after a timeout.
* Coroutine HTTP helpers preserve empty and zero bodies. The stream driver returns real status codes, headers and cookies, including for error responses. Cookie values containing `=` are preserved, and malformed cookies are ignored. Request bodies of `'0'`, `0` and empty arrays are sent consistently.
* Negative initial `WaitGroup` counters and negative `parallel()` counts are rejected before tasks start; `WaitGroup::wait()` clears its waiting state even on exceptions.
* HTTP/2 multiplexed connections are recycled after 128 abandoned streams remain unanswered, bounding retained state. This closes other in-flight requests; the next `request()` reconnects.
* String wrappers handle the end-of-string index, empty strings and negative indices without warnings; `trim('0')` honors its character mask. `MultibyteStringObject` reads, reverses, changes case and splits chunks by character.
* `\Swoole\ArrayObject::get()` throws `ArrayKeyNotExists` for missing non-string keys, and `randomGet()` returns `null` for an empty array.
* `swoole_is_in_container()` recognizes markers at offset zero and handles unavailable procfs. `swoole_container_cpu_num()` handles whitespace-separated cgroup quotas and falls back to the host CPU count for unavailable or invalid quota data.
* Default remote object server startup has a ten-second timeout, configurable through the `default_remote_object_server_startup_timeout` library option in seconds. Startup waits for a listening socket, detects failed processes, reports decoded exit codes, drains process output while waiting, and releases the startup lock on failure.
* `src/vendor_init.php` no longer redeclares constants and global functions when `swoole.enable_library=On`; the Composer autoloader can now be loaded alongside the embedded library, and its PSR-4 rules supply the Composer-only components the extension does not pack.
* `\Swoole\Grpc\Client` keeps a response that arrives while `send()` is still writing, and drops a stream id from a connection that has since been replaced.
* `\Swoole\Grpc\StreamingCall::cancel()` removes the stream from the shared connection, and `push()` no longer writes when the stream failed to open.
* A per-call `timeout` limits the local wait. A wait that runs out is `DEADLINE_EXCEEDED`.
* A gRPC message larger than 4MB is rejected.
* `\Swoole\Grpc\Client` is closed when the last reference to it is dropped. A `\Swoole\Grpc\VirtualClient` that borrowed its connection does not close that connection on destruction.
* An illegal address in `\Swoole\Grpc\Client`'s `endpoints` option is rejected.
* The gRPC retry interceptor caps the delay between attempts and stops once the call's deadline has passed.
* `\Swoole\Database\MysqliProxy` restores `autocommit(false)` after a reconnect.
* `\Swoole\Database\PDOProxy` and `\Swoole\Database\PDOStatementProxy` reconnect after a lost connection when the error mode is not the exception mode.
* `\Swoole\Kafka` retries a produce while the partition leader is still being elected, including a topic that was just created. With automatic topic creation off, a missing topic is reported instead of being requested again without end.
* `\Swoole\Kafka` keeps a numeric topic name as a string when assigning partitions. A missing `groupInstanceId` is left unset, and a static member reuses its member id when it rejoins. A produce or fetch whose connection was closed by the broker is sent again on a new connection. An API version the broker rejects is requested again at the next lower version. A fetch uses the configured `maxBytes` for each partition, and a response that contains more than one record batch is read in full, so `minBytes` can gather more than one record. Metadata for a topic replaces the previous copy instead of being kept alongside it.

### 6.3.0-rc2 (2026-11-18)

Built-in PHP library included in [Swoole v6.3.0-rc2](https://github.com/swoole/swoole-src/releases/tag/v6.3.0-rc2).

This release includes all the changes of Swoole Library 6.2.4 (see below), plus:

Backward-incompatible changes:

* Dropped support for Swoole below 6.3.
* `$array[] = $value` on a `\Swoole\ArrayObject` appends the value, as `$array[null] = $value` does now. Both used to write to the empty-string key.
* `\Swoole\Database\PDOPool::put()` and `\Swoole\Database\MysqliPool::put()` roll back a transaction left open on the connection, restore autocommit, and replace a connection that cannot be cleaned. The mysqli pool does not see a transaction started with `query('START TRANSACTION')`.
* `\Swoole\Database\PDOProxy::inTransaction()` reports the transaction the driver reports after the last call, so it sees one started by hand, e.g. with `exec('BEGIN')`, and no longer reports one ended with `exec('COMMIT')` or by an implicit commit. The protected property `$inTransaction` is removed.
* `\Swoole\Database\RedisPool::put()` brings a connection left in MULTI or pipeline mode back to the normal mode, discarding the queued commands, and replaces a connection that cannot be brought back.
* The coroutine curl handler throws a `\Swoole\Curl\Exception` instead of sending a password when `CURLOPT_HTTPAUTH` or `CURLOPT_PROXYAUTH` excludes `CURLAUTH_BASIC`, the only way it can authenticate. It sent the password the basic way regardless.
* The database proxies use the parameter names of PHP's own methods, so a call that passes the old names by name fails: `bindParam()`, `bindColumn()` and `bindValue()` of `\Swoole\Database\PDOStatementProxy`, `attr_set()` of `\Swoole\Database\MysqliStatementProxy` and `change_user()` of `\Swoole\Database\MysqliProxy`.
* Parameters that had no type now have one, so an argument of another type fails with a `TypeError`, e.g. in `\Swoole\NameResolver::__construct()`, `\Swoole\FastCGI\HttpRequest::withQuery()`, `\Swoole\ArrayObject::map()`, `\Swoole\Thread\Runnable::__construct()` and `swoole_curl_setopt_array()`.
* `nikic/php-parser` is now suggested, not required. `\Swoole\Thread\Pool` needs it unless `withClassDefinitionFile()` is used.
* Return values of functions that replace native ones when they are hooked now match the native functions:
  * `\Swoole\Curl\Handler::getContent()` and `swoole_curl_multi_getcontent()` return `null` instead of `false` for a closed handle, and `\Swoole\Curl\Handler::reset()` returns `true` on success while `swoole_curl_reset()` returns nothing.
  * `swoole_socket_create()` and `swoole_socket_create_listen()` return `false` with a warning instead of throwing, and `swoole_socket_recv()` sets its buffer to `null` instead of `false` on failure.
  * `swoole_exec()` returns `''` instead of `false` for a command without output and replaces an `$output` that is not an array, and `swoole_shell_exec()` returns `false` instead of `null` when the command cannot be run.

Added:

* `\Swoole\MongoDB\Client` is now available when the library is installed through Composer.
* The admin server reports memory and CPU usage on macOS, where `shell_exec()` is enabled.
* The coroutine curl handler tries the addresses of a `CURLOPT_RESOLVE` entry, `HOST:PORT:ADDRESS[,ADDRESS]...`, in turn until one can be connected to, within `CURLOPT_CONNECTTIMEOUT` for all of them, as libcurl does. It used the first one only. A `CURLOPT_PREREQFUNCTION` callback runs once for each address tried.
* `\Swoole\ConnectionPool::withConnection()` runs a callback with a connection from the pool and puts the connection back afterwards, also when the callback throws, so that no connection is lost to an exception.
* `\Swoole\Coroutine\FastCGI\Proxy::withConnectionPool()` keeps connections to the FastCGI server open for reuse. Off by default. A request that finds its connection closed by the server is sent again only when its method is idempotent, e.g. GET but not POST.
* `\Swoole\Coroutine\FastCGI\Client::isConnected()` tells whether the client holds a connection kept open by an earlier request.

Changed:

* Under Composer, `src/vendor_init.php` is now the only `autoload.files` entry and loads the other files itself.
* `ext-posix` is now suggested, not required, so that Composer installs the library on Windows. Only the default remote object server needs it.
* Modernized the codebase for PHP 8.2+.
* `\Swoole\Coroutine\Server` no longer stops on an accept error that concerns one incoming connection only, such as `ECONNABORTED`, and raises a warning when such errors keep coming.
* FastCGI: a request body is encoded in linear instead of quadratic time, and stream records are no longer decoded twice.

Deprecated:

* `\Swoole\Constant::OPTION_SOCKET_DONTWAIT`. Swoole removed the option in 6.1.0, and the constant will be removed in Swoole 6.4 or later.

Removed:

* The fallback definition of `CURLOPT_RESOLVE`, which PHP always defines.

## 6.2

### 6.2.7 (2026-11-26)

Built-in PHP library included in [Swoole v6.2.7](https://github.com/swoole/swoole-src/releases/tag/v6.2.7).

This release is the same as Swoole Library [v6.2.6](https://github.com/swoole/library/releases/tag/v6.2.6).

### 6.2.6 (2026-11-17)

Built-in PHP library included in [Swoole v6.2.6](https://github.com/swoole/swoole-src/releases/tag/v6.2.6).

This release is the same as Swoole Library [v6.2.5](https://github.com/swoole/library/releases/tag/v6.2.5).

### 6.2.5 (2026-11-07)

Built-in PHP library included in [Swoole v6.2.5](https://github.com/swoole/swoole-src/releases/tag/v6.2.5).

This release is the same as Swoole Library [v6.2.4](https://github.com/swoole/library/releases/tag/v6.2.4).

### 6.2.4 (2026-10-25)

Built-in PHP library included in [Swoole v6.2.4](https://github.com/swoole/swoole-src/releases/tag/v6.2.4).

Added:

* PR swoole/library#185: Added `\Swoole\Coroutine\Http2\MultiplexClient`, an HTTP/2 client that multiplexes requests from many coroutines over one shared connection, reconnects on demand, and closes an idle connection after a configurable period (options `heartbeat_check_interval` and `heartbeat_idle_time`) (by @tw2066).
* PR swoole/library#187: `\Swoole\Database\RedisConfig::withAuth()` now also accepts a `[username, password]` array for Redis ACL authentication (by @catchem88). A class extending `RedisConfig` that overrides `withAuth()` or redeclares `$auth` has to widen its `string` type to `string|array`.
* PR swoole/library#190: Support the `CURLOPT_PREREQFUNCTION` option in the coroutine curl handler; on PHP versions without the native constants, use `\Swoole\Curl\CURLOPT_PREREQFUNCTION`, `\Swoole\Curl\CURL_PREREQFUNC_OK` and `\Swoole\Curl\CURL_PREREQFUNC_ABORT` (by @lazerg).
* PR swoole/library#191: Support the `http2_max_headers` server option, with the constant `\Swoole\Constant::OPTION_HTTP2_MAX_HEADERS`; it takes effect on Swoole 6.3.0 and later (by @NathanFreeman).
* `\Swoole\Database\MysqliProxy::inTransaction()` and `reset()`, which report and forget the transaction state the proxy tracks. `\Swoole\Database\MysqliPool::get()` hands out a connection with that state reset.
* `\Swoole\RemoteObject\Exception::getRemoteClass()` and `getRemoteCode()`, which give the class and the code of an exception thrown on the server.

Changed:

* `\Swoole\Server\Helper` uses the `\Swoole\Constant::OPTION_*` constants instead of string literals in its option tables and lookups.
* The FastCGI `Params` record encodes and decodes its parameters in linear time, about 2.5 and 8 times faster than before; the bytes produced and the parameters read are the same.
* `\Swoole\ArrayObject::lastIndexOf()` and `remove()` with `$loop` find their keys in one `array_keys()` call instead of walking the array in PHP, with the same results.
* `\Swoole\StringObject::endsWith()` uses `str_ends_with()` and no longer scans the whole string, with the same results.

Removed:

* Dropped support for PHP below 8.2 and Swoole below 6.2.

Fixed:

* PR swoole/library#192: Report fatal `\Swoole\Coroutine\Server` accept failures through `start()` and `errCode` (by @binaryfire).
* PR swoole/library#193: Fixed a memory leak in `\Swoole\RemoteObject\Client`, present since 6.2.0, where every client was kept alive for the lifetime of the process (issue swoole/swoole-src#6191). `\Swoole\RemoteObject\Client::getInstance()` now returns `null` for a client that is gone, and a client can no longer be cloned.
* Fixed a startup race in the default remote object server that let a coroutine see the server as ready while another one was still starting it ([commit](https://github.com/swoole/library/commit/b0ba7b46d995feff9427b83ceedfcc87e8ca96e8)).
* A failed reconnect left a database statement proxy wrapping `false` ([commit](https://github.com/swoole/library/commit/63f1fe387f78627ff1904de3e49ee6894adfd240)).
* `\Swoole\RemoteObject\Client` now throws a `\Swoole\RemoteObject\Exception` on a response that does not unserialize.
* An empty FastCGI response is now reported as `502 Invalid FastCGI Response`.
* `\Swoole\Coroutine\FastCGI\Client` kept a connection whose response could not be parsed, and the next request sent over it read the rest of that response as its own.
* A `\Swoole\RemoteObject\Client` used from several coroutines at once ended the process with a fatal "Socket has already been bound to another coroutine"; calls through one client are now serialized.
* `swoole_container_cpu_num()` ignored the CPU quota of cgroup v2 containers.
* The mysqli proxies did not reconnect after a lost connection under the default mysqli report mode of PHP 8.1+, where failures are thrown as `\mysqli_sql_exception`.
* The mysqli proxies no longer reconnect inside a transaction, and report a lost connection in a method they do not retry, such as `store_result()`, where they returned `false`.
* `\Swoole\Database\MysqliStatementProxy` did not re-bind the `bind_result()` variables correctly after a reconnect, and retried `fetch()` on a statement that was prepared again but never executed.
* `\Swoole\Database\MysqliStatementProxy` did not recover from a second lost connection on the same statement.
* `\Swoole\Database\PDOStatementProxy` turned a connection lost while reading rows into an empty result, and did not recover from a second lost connection on the same statement. It now retries `execute()` only, and reports a lost connection in any other method.
* `\Swoole\Database\PDOStatementProxy`: after a connection lost inside a transaction started by hand, e.g. with `exec('BEGIN')`, `execute()` ran the statement again on a new connection, outside the transaction. The lost connection is now reported.
* The database proxies recognise more lost-connection errors: SSL failures during a query, PostgreSQL's `canceling statement due to conflict with recovery`, and the PlanetScale PostgreSQL / pg_bouncer messages, in line with Laravel's list.
* `\Swoole\Database\RedisPool` passed the `connect()` arguments in the wrong positions when only some of the connect timeout, retry interval and read timeout were configured.
* `\Swoole\Coroutine\Server` never backed off when a coroutine could not be created for an accepted connection.
* A FastCGI request body of `"0"` was dropped as empty.
* An exception the remote object server caught became a `TypeError` on the client when its code was not an integer, as with a `\PDOException`, and so did the server's own errors such as an invalid API key. Both now arrive as a `\Swoole\RemoteObject\Exception`.
* `\Swoole\NameResolver\Nacos::getCluster()` threw a `TypeError`, because Nacos reports the weight of a node as a float.
* Several scripts under `examples/` did not run: the remote object, Nacos, Consul, PDO and short name examples.
* `\Swoole\ConnectionPool::close()` failed with an `Error` when called twice, and `fill()` on a closed pool made connections only to drop them.
* `\Swoole\Database\PDOProxy`: `query()` and `prepare()` failed with a `TypeError` outside the exception error mode.
* `\Swoole\Database\PDOProxy`: `query()`, `exec()` and `beginTransaction()` did not reconnect after a connection lost outside a transaction on PostgreSQL.
* `\Swoole\Database\PDOProxy` stayed on a dead connection after a connection lost inside a transaction, and on PostgreSQL after a reconnect that failed. The next call now reconnects, and `rollBack()` of the transaction lost with the connection returns `true`.
* `\Swoole\ArrayObject` and `swoole_array_default_value()` raised a deprecation on PHP 8.5 when given a `null` key, which still stands for the empty string.
* The mysqli proxies raised a warning on `prepare(query: ...)`, with the query passed by name, and could not prepare that statement again after a reconnect.
* `\Swoole\Database\PDOStatementProxy`: after a reconnect, a statement used the value a variable had when `bindParam()` was called, not its present one, and no longer filled the variables of `bindColumn()`.
* `\Swoole\Database\PDOStatementProxy::bindColumn()` threw a `TypeError` when called without a type.
* `isset()` and `empty()` on an offset of a `\Swoole\RemoteObject` always failed with a `TypeError`.
* `\Swoole\Database\PDOStatementProxy`: after a reconnect, a parameter bound by both `bindValue()` and `bindParam()` could take the binding made first instead of the one made last.
* Array access on a `\Swoole\RemoteObject` used the properties of the object on the server instead of its `ArrayAccess` implementation.
* The remote object server passed `null` to a function called with a remote object it no longer has, where it now reports the object as not found.
* The default remote object server did not start in a directory whose path has a space or a quote in it.
* `isset()`, `empty()` and `??` on a property of a `\Swoole\RemoteObject` treated the property as unset without asking the server, and `unset()` did not reach the server.

### 6.2.3 (2026-09-22)

Built-in PHP library included in [Swoole v6.2.3](https://github.com/swoole/swoole-src/releases/tag/v6.2.3).

This release is the same as Swoole Library [v6.2.2](https://github.com/swoole/library/releases/tag/v6.2.2).

### 6.2.2 (2026-07-08)

Built-in PHP library included in [Swoole v6.2.2](https://github.com/swoole/swoole-src/releases/tag/v6.2.2).

Changed:

* Process-related helper functions now use `pcntl_waitpid()` when running in a non-coroutine environment.
* Refactored how the default remote object server directory is resolved in `src/functions.php`.

Fixed:

* PR swoole/library#189: Fix a PHP 8.5 deprecation notice about null array keys in method `\Swoole\ArrayObject::valid()`.

### 6.2.1 (2026-05-15)

Built-in PHP library included in [Swoole v6.2.1](https://github.com/swoole/swoole-src/releases/tag/v6.2.1).

Changed:

* PR swoole/library#186: Expanded the lost-connection detection heuristics of `\Swoole\Database\DetectsLostConnections` with many additional error message patterns (SSL timeouts, connection-refused/network-unreachable variants, Vitess/VTGate errors, access denied, and more), improving automatic reconnection for the database connection pools.
* `src/vendor_init.php` now also loads the `ext/curl.php`, `ext/sockets.php`, and `ext/standard.php` coroutine patches when the library is installed via Composer.

Fixed:

* Fix the startup logic of the default remote object server to use `\Swoole\Coroutine\System::waitpid()` instead of `proc_close()`, avoiding blocking behavior outside of a coroutine environment.

### 6.2.0 (2026-04-07)

Built-in PHP library included in [Swoole v6.2.0](https://github.com/swoole/swoole-src/releases/tag/v6.2.0).

Added:

* PR swoole/library#183: Added the [\Swoole\RemoteObject module](https://github.com/swoole/library/tree/v6.2.0/src/core/RemoteObject) for transparently calling objects hosted on a remote server, including a client, context, proxy trait, and server implementation.
* Added `ext-mongodb` hook support for the Remote Object service.
* Added examples for the remote object service (client, server bootstrap, MongoDB usage).

Changed:

* The Remote Object service uses PHP serialization instead of JSON encoding for its wire format, since JSON does not support binary content.
* The default remote object server is now initialized automatically when a remote object call occurs.

Removed:

* Dropped support for PHP 8.0 and 8.1.

## 6.1

### 6.1.14 (2026-11-26)

Built-in PHP library included in [Swoole v6.1.14](https://github.com/swoole/swoole-src/releases/tag/v6.1.14).

This release is the same as Swoole Library [v6.1.13](https://github.com/swoole/library/releases/tag/v6.1.13).

### 6.1.13 (2026-11-17)

Built-in PHP library included in [Swoole v6.1.13](https://github.com/swoole/swoole-src/releases/tag/v6.1.13).

This release is the same as Swoole Library [v6.1.12](https://github.com/swoole/library/releases/tag/v6.1.12).

### 6.1.12 (2026-11-07)

Built-in PHP library included in [Swoole v6.1.12](https://github.com/swoole/swoole-src/releases/tag/v6.1.12).

This release is the same as Swoole Library [v6.1.11](https://github.com/swoole/library/releases/tag/v6.1.11).

### 6.1.11 (2026-10-25)

Built-in PHP library included in [Swoole v6.1.11](https://github.com/swoole/swoole-src/releases/tag/v6.1.11).

This release is the same as Swoole Library [v6.1.10](https://github.com/swoole/library/releases/tag/v6.1.10).

### 6.1.10 (2026-09-15)

Built-in PHP library included in [Swoole v6.1.10](https://github.com/swoole/swoole-src/releases/tag/v6.1.10).

This release is the same as Swoole Library [v6.1.9](https://github.com/swoole/library/releases/tag/v6.1.9).

### 6.1.9 (2026-07-07)

Built-in PHP library included in [Swoole v6.1.9](https://github.com/swoole/swoole-src/releases/tag/v6.1.9).

This release is the same as Swoole Library [v6.1.8](https://github.com/swoole/library/releases/tag/v6.1.8).

### 6.1.8 (2026-04-28)

Built-in PHP library included in [Swoole v6.1.8](https://github.com/swoole/swoole-src/releases/tag/v6.1.8).

This release is the same as Swoole Library [v6.1.7](https://github.com/swoole/library/releases/tag/v6.1.7).

### 6.1.7 (2026-02-25)

Built-in PHP library included in [Swoole v6.1.7](https://github.com/swoole/swoole-src/releases/tag/v6.1.7).

This release is the same as Swoole Library [v6.1.6](https://github.com/swoole/library/releases/tag/v6.1.6).

### 6.1.6 (2025-12-28)

Built-in PHP library included in [Swoole v6.1.6](https://github.com/swoole/swoole-src/releases/tag/v6.1.6).

This release is the same as Swoole Library [v6.1.5](https://github.com/swoole/library/releases/tag/v6.1.5).

### 6.1.5 (2025-12-21)

Built-in PHP library included in [Swoole v6.1.5](https://github.com/swoole/swoole-src/releases/tag/v6.1.5).

This release is the same as Swoole Library [v6.1.4](https://github.com/swoole/library/releases/tag/v6.1.4).

### 6.1.4 (2025-12-06)

Built-in PHP library included in [Swoole v6.1.4](https://github.com/swoole/swoole-src/releases/tag/v6.1.4).

This release is the same as Swoole Library [v6.1.3](https://github.com/swoole/library/releases/tag/v6.1.3).

### 6.1.3 (2025-11-26)

Built-in PHP library included in [Swoole v6.1.3](https://github.com/swoole/swoole-src/releases/tag/v6.1.3).

This release is the same as Swoole Library [v6.1.2](https://github.com/swoole/library/releases/tag/v6.1.2).

### 6.1.2 (2025-11-11)

Built-in PHP library included in [Swoole v6.1.2](https://github.com/swoole/swoole-src/releases/tag/v6.1.2).

This release is the same as Swoole Library [v6.1.1](https://github.com/swoole/library/releases/tag/v6.1.1).

### 6.1.1 (2025-10-30)

Built-in PHP library included in [Swoole v6.1.1](https://github.com/swoole/swoole-src/releases/tag/v6.1.1).

Changed:

* Prettified the output of function `\Swoole\Coroutine\deadlock_check()`: the deadlock report now uses consistently indented and width-aligned separators, per-coroutine backtrace sections, and a closing separator line, making the fatal deadlock message easier to read (see [swoole/swoole-src#5278](https://github.com/swoole/swoole-src/issues/5278)).

### 6.1.0 (2025-10-24)

Built-in PHP library included in [Swoole v6.1.0](https://github.com/swoole/swoole-src/releases/tag/v6.1.0).

Added:

* The curl handler now supports setting `CURLOPT_WRITEFUNCTION` to `true`, enabling streaming of HTTP chunked data (see [examples/curl/write_func.php](https://github.com/swoole/library/blob/v6.1.0/examples/curl/write_func.php)).
* Added server port options `ssl_cafile` and `ssl_capath` to class `\Swoole\Constant`.

Removed:

* Removed the obsolete coroutine option `max_concurrency` from class `\Swoole\Constant`.

Fixed:

* The curl handler now handles duplicate HTTP response headers correctly, passing every occurrence to the header callback instead of only the last one.
* Fix the docblock of method `\Swoole\Database\RedisPool::get()` to include its `$timeout` parameter, improving IDE and static analysis support.

## 6.0

### 6.0.2 (2025-03-21)

Built-in PHP library included in [Swoole v6.0.2](https://github.com/swoole/swoole-src/releases/tag/v6.0.2).

This release is the same as Swoole Library [v6.0.1](https://github.com/swoole/library/releases/tag/v6.0.1).

### 6.0.1 (2025-02-14)

Built-in PHP library included in [Swoole v6.0.1](https://github.com/swoole/swoole-src/releases/tag/v6.0.1).

Added:

* Added io_uring constants ([commit](https://github.com/swoole/library/commit/67e2322ddf9d12dd5d18f9b1c006d3390963c413)).

### 6.0.0 (2024-12-16)

Built-in PHP library included in [Swoole v6.0.0](https://github.com/swoole/swoole-src/releases/tag/v6.0.0).

Removed:

* Drop support for PHP 8.0.
* Deprecated option constants removed from class `\Swoole\Constant`.

Added:

* Added [\Swoole\Thread classes](https://github.com/swoole/library/tree/v6.0.0/src/core/Thread).
* PR swoole/library#177: Added io_uring constants.

Fixed:

* Fix swoole/swoole-src#5595: curl option `CURLOPT_BINARYTRANSFER` removed.

Changed:

* Added Swoole server option `init_arguments` and `bootstrap` ([commit](https://github.com/swoole/library/commit/fa7b522bcdd905d18e08b545edb54d142c766064)).

## 5.1

### 5.1.3 (2024-06-06)

Built-in PHP library included in [Swoole v5.1.3](https://github.com/swoole/swoole-src/releases/tag/v5.1.3).

Fixed:

* PR swoole/library#169: Fix broken requests when keep-alive is turned on in the FastCGI client. (by @NathanFreeman)
* PR swoole/library#170: Enhance database pool stability by verifying PDO connection existence while fetching. (by @DevZer0x00)
* PR swoole/library#172: Add keyword "Broken Pipe" for detecting lost DB connections. (by @kingIZZZY)
* Fix accessing undefined properties in method \Swoole\NameResolver::checkResponse(). ([commit](https://github.com/swoole/library/commit/7a6396e45f4d4517a049584a746285d6501cf71d))
* Fix the implementation of method `\Swoole\MultibyteStringObject::chunk()`. ([commit](https://github.com/swoole/library/commit/031eba5f6db2ffac66ce1cca6d1d63a213203724))
* Connection pool in Swoole does not support in-memory or temporary SQLite databases. ([commit](https://github.com/swoole/library/commit/eaf6a43f2fdd403e7d4968fd6f4bd0d1b05e48c3))

Changed:

* Refactor: Rename parameter in method `\Swoole\Database\PDOStatementProxy::setFetchMode()` for consistency.
* Refactor: Rename parameter in method `\Swoole\MultibyteStringObject::substr()` for consistency.
* Refactor: Enhance method `\Swoole\FastCGI\Message::withBody()` with explicit parameter type.
* Refactor: Rename parameter and default value of method `\Swoole\StringObject::chunkSplit()` for consistency. ([commit](https://github.com/swoole/library/commit/031eba5f6db2ffac66ce1cca6d1d63a213203724))
* Refactor: Rename parameter in method `\Swoole\StringObject::chunk()` for consistency. ([commit](https://github.com/swoole/library/commit/031eba5f6db2ffac66ce1cca6d1d63a213203724))
* Refactor: Method `\Swoole\ArrayObject::serialize()` returns string instead of stringable object. ([commit](https://github.com/swoole/library/commit/7a08418b2470284418b49268a5469931315a3fdc))
* FastCGI: Make constructor argument required for records. ([commit](https://github.com/swoole/library/commit/497bb74eaad51f661c91bc936f976b8660ce716c))

### 5.1.2 (2024-01-24)

Built-in PHP library included in [Swoole v5.1.2](https://github.com/swoole/swoole-src/releases/tag/v5.1.2).

Removed:

* Dropped support for PHP 7 (from PHP 7.2 to 7.4). PHP 7 is not supported in Swoole v5.0.0 and later; there is no need to support PHP 7 in Swoole Library anymore.

Fixed:

* Fix return type of method _\Swoole\FastCGI\HttpRequest::withBody()_. ([commit](https://github.com/swoole/library/commit/d204c4407357436a73157c454c471916b563ec63))
* Fix return value of method _\Swoole\Server\Admin::start()_. ([commit](https://github.com/swoole/library/commit/f211ae16cb3075b5977c52d7fd8f4896a8c51dc7))
* Fix method _\Swoole\MultibyteStringObject::ipos()_. ([commit](https://github.com/swoole/library/commit/3a543c1dc5f116f3fbd96c69b83413193f050086))
* Fix incorrect operator precedence used in method _\Swoole\Coroutine\Admin::start()_. ([commit](https://github.com/swoole/library/commit/49ed9a7b7ad1678a602310c50149f0e46ec0927a))
* Fix issue swoole/library#164 : set_charset() should be called only if DB connection succeeds. (thanks @timaelliott)

Changed:

* PR swoole/library#160: Allow to pass array key/index to the callback function of function _\Swoole\Coroutine::map()_. (by @maxiaozhi)
* PR swoole/library#166: Support configurable options for _Redis_. (by @sy-records)
* Add option _write_func_ to class _\Swoole\Constant_. ([commit](https://github.com/swoole/library/commit/9504fec3ee5e8583aba99cf524a73b6f1b316d14))
* Improved type declarations and return types.

### 5.1.1 (2023-11-26)

Built-in PHP library included in [Swoole v5.1.1](https://github.com/swoole/swoole-src/releases/tag/v5.1.1).

This release is the same as Swoole Library [v5.1.0](https://github.com/swoole/library/releases/tag/v5.1.0).

### 5.1.0 (2023-09-28)

Built-in PHP library included in [Swoole v5.1.0](https://github.com/swoole/swoole-src/releases/tag/v5.1.0).

Added:

* PR swoole/library#163: support database connection pools of _ODBC_, _SQLite_, _PostgreSQL_, and _Oracle_ via PDO. (by @NathanFreeman)

Fixed:

* Issue swoole/library#156: PDO Exceptions thrown from Swoole Library should be the same as those from PHP. (by @NathanFreeman)

## 5.0

### 5.0.3 (2023-04-26)

Built-in PHP library included in [Swoole v5.0.3](https://github.com/swoole/swoole-src/releases/tag/v5.0.3).
