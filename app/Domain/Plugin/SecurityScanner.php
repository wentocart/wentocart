<?php

namespace App\Domain\Plugin;

use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Static checks on an app's files before it is installed.
 *
 * PHP is read token by token, so the checks see what the code calls rather than what its text contains: a method that
 * happens to be named exec() is fine, while \exec(), 'exec'(), array_map('exec', ...) and other indirect ways to reach a
 * blocked function are refused. Safe apps get the strict rules; certified apps are reviewed by a person, and the scanner
 * only applies the rules that hold for every app.
 */
class SecurityScanner
{
    /** @var list<string> */
    protected array $allowed = [
        'json', 'php', 'css', 'js', 'mjs', 'txt', 'md', 'svg',
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'woff', 'woff2',
    ];

    /** @var list<string> Functions no app may call. */
    protected array $forbiddenCalls = [
        'eval', 'assert', 'create_function', 'extract',
        'exec', 'system', 'passthru', 'shell_exec', 'proc_open', 'popen', 'pcntl_exec',
        'dl', 'phpinfo', 'posix_kill', 'posix_getpwuid',
        'curl_exec', 'curl_multi_exec', 'file_get_contents', 'file_put_contents',
        'fopen', 'fwrite', 'unlink', 'rmdir', 'mkdir', 'chmod', 'chown', 'symlink',
        'move_uploaded_file', 'unserialize', 'highlight_file', 'show_source',
        'stream_socket_client', 'fsockopen', 'pfsockopen', 'socket_create', 'mail',
        'base_path', 'app_path', 'storage_path', 'public_path', 'config_path',
        'database_path', 'resource_path', 'lang_path',
        'env', 'getenv', 'putenv',
        'mysqli_connect', 'mysql_query',
        'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
        'register_shutdown_function', 'register_tick_function',
        'ini_set', 'ini_alter', 'parse_ini_file',
        'proc_nice', 'proc_terminate', 'proc_get_status',
        'mb_send_mail', 'imap_open', 'apache_setenv', 'get_cfg_var', 'set_include_path',
        'debug_backtrace', 'debug_print_backtrace', 'get_defined_vars', 'get_defined_constants',
        'readfile', 'file', 'fpassthru', 'symlink', 'link', 'lchown', 'lchgrp', 'chgrp',
    ];

    /**
     * Safe apps only: filesystem, network and process functions. Certified apps are reviewed instead.
     *
     * @var list<string>
     */
    protected array $safeForbiddenCalls = [
        'error_log', 'copy', 'rename', 'touch', 'tempnam', 'tmpfile', 'glob', 'scandir', 'opendir', 'readdir', 'dir',
        'is_file', 'is_dir', 'file_exists', 'filesize', 'filemtime', 'fileatime', 'filectime', 'fileperms',
        'fileowner', 'is_readable', 'is_writable', 'is_writeable', 'is_link', 'realpath', 'readlink', 'stat',
        'lstat', 'chdir', 'chroot', 'getcwd', 'disk_free_space', 'disk_total_space',
        'getimagesize', 'get_meta_tags', 'exif_read_data', 'simplexml_load_file', 'curl_init',
        'header', 'header_remove', 'setcookie', 'setrawcookie', 'http_response_code',
        'set_time_limit', 'ignore_user_abort', 'iterator_apply', 'spl_autoload_register',
        'set_error_handler', 'set_exception_handler', 'constant',
        // Callbacks hidden inside an array argument, and XML loaders that read local files through entities.
        'preg_replace_callback_array', 'filter_var_array', 'filter_input_array', 'simplexml_load_string',
        'libxml_set_external_entity_loader', 'xml_set_element_handler', 'xml_set_character_data_handler',
        'xml_set_default_handler', 'xml_set_external_entity_ref_handler', 'xml_set_processing_instruction_handler',
        'xml_set_start_namespace_decl_handler', 'xml_set_end_namespace_decl_handler', 'xml_set_notation_decl_handler',
        'xml_set_unparsed_entity_decl_handler', 'xml_set_object', 'stream_wrapper_register', 'class_alias',
    ];

    /** @var string Safe apps: whole families of functions, by name prefix or suffix. */
    protected string $safeForbiddenPattern = '/^(?:gz|bz|zip_|ftp_|ssh2_|socket_|stream_|posix_|pcntl_|proc_|imap_|ldap_|mysqli?_|pg_|sqlite|odbc_|dba_|apcu?_|opcache_|curl_|ob_|session_|imagecreatefrom|image(?:png|jpeg|gif|webp|bmp|wbmp|gd2?|avif|xbm)$|finfo_|f(?:open|read|write|gets|getc|getcsv|puts|putcsv|close|flush|truncate|lock|seek|stat|scanf|eof|tell|passthru))|_file$|^file/';

    /**
     * Laravel helpers that hand a Safe app the service container, the request, the session, config or the auth guards,
     * which reach past the capabilities it declared. ctx()->shop() and the request object passed to pages cover the
     * legitimate uses (shop name and URL, locale, signed-in customer, cart).
     *
     * @var list<string>
     */
    protected array $safeForbiddenHelpers = [
        'app', 'resolve', 'config', 'auth', 'request', 'session', 'cache', 'cookie', 'event', 'dispatch',
        'dispatch_sync', 'broadcast', 'decrypt', 'response', 'view', 'policy', 'old', 'logger',
        // Build any class named by a string argument.
        'throw_if', 'throw_unless',
    ];

    /**
     * Functions that take a callback. In a Safe app the callback must be written out (a closure, an arrow function,
     * a first-class callable or [$this, 'method']), never a string or a variable that could name a blocked function.
     *
     * @var array<string, int|list<int>> function => zero-based position(s) of its callback arguments; a negative
     *                                    position counts from the end (-1 is the last argument), for the variadic
     *                                    array_udiff() family whose callbacks come after any number of arrays
     */
    protected array $callbackArguments = [
        'array_map' => 0, 'array_filter' => 1, 'array_walk' => 1, 'array_walk_recursive' => 1, 'array_reduce' => 1,
        'usort' => 1, 'uasort' => 1, 'uksort' => 1, 'preg_replace_callback' => 1, 'ob_start' => 0,
        'header_register_callback' => 0, 'iterator_apply' => 1, 'mb_ereg_replace_callback' => 1,
        'register_shutdown_function' => 0, 'spl_autoload_register' => 0, 'set_error_handler' => 0,
        'set_exception_handler' => 0, 'filter_var' => 2, 'filter_input' => 3,
        // Laravel helpers that call their callback argument.
        'with' => 1, 'transform' => 1, 'optional' => 1, 'rescue' => 0, 'retry' => 1, 'tap' => 1,
        'array_find' => 1, 'array_find_key' => 1, 'array_any' => 1, 'array_all' => 1,
        // Variadic: callbacks are the last argument(s).
        'array_udiff' => -1, 'array_uintersect' => -1, 'array_diff_ukey' => -1, 'array_intersect_ukey' => -1,
        'array_diff_uassoc' => -1, 'array_intersect_uassoc' => -1, 'array_udiff_assoc' => -1,
        'array_uintersect_assoc' => -1, 'array_udiff_uassoc' => [-1, -2], 'array_uintersect_uassoc' => [-1, -2],
    ];

    /**
     * Built-in classes that reach the filesystem, the database, the network or other code. Safe apps may not use them
     * (certified apps are reviewed; Reflection stays blocked for every app through $forbiddenSubstrings).
     *
     * @var list<string>
     */
    protected array $forbiddenClasses = [
        'pdo', 'mysqli', 'sqlite3', 'ziparchive', 'phar', 'phardata', 'soapclient', 'soapserver',
        'splfileobject', 'splfileinfo', 'spltempfileobject', 'directoryiterator', 'filesystemiterator',
        'recursivedirectoryiterator', 'globiterator', 'finfo', 'xmlreader', 'domdocument', 'simplexmlelement',
        'reflectionclass', 'reflectionfunction', 'reflectionmethod', 'reflectionobject', 'reflectionproperty',
        'reflectionenum', 'reflectionnamedtype', 'reflectionparameter', 'reflectionclassconstant', 'reflectionfiber',
        'reflectiongenerator', 'reflectionextension', 'reflectionzendextension', 'reflection',
        'xmlwriter', 'xsltprocessor', 'sessionhandler', 'curlfile', 'curlstringfile', 'com', 'dotnet', 'ffi',
        'imagick', 'snmp', 'memcached', 'redis', 'pharfileinfo', 'splfileinfo',
        // Classes that call a callable handed to them.
        'callbackfilteriterator', 'recursivecallbackfilteriterator', 'fiber', 'domxpath', 'xmlparser',
    ];

    /**
     * Plugin classes a Safe app may construct or call statically. Everything else in App\Domain\Plugin takes a
     * manifest and enforces its capabilities, so building one with a forged manifest would skip them.
     *
     * @var list<string>
     */
    protected array $safePluginClassesAllowed = [
        'app\\domain\\plugin\\pagedocument',
        'app\\domain\\plugin\\support\\modulerequest',
        'app\\domain\\plugin\\support\\pluginresponse',
    ];

    /**
     * Names that run code or touch files. As a string argument of a plain function call they are refused anywhere,
     * since almost any built-in that takes a name can end up calling it.
     *
     * @var list<string>
     */
    protected array $executingNames = [
        'exec', 'system', 'passthru', 'shell_exec', 'proc_open', 'popen', 'pcntl_exec', 'assert', 'create_function',
        'phpinfo', 'unserialize', 'file_put_contents', 'file_get_contents', 'fopen', 'unlink', 'extract', 'dl', 'putenv',
        'call_user_func', 'call_user_func_array', 'readfile',
    ];

    /**
     * Base classes a Safe app may extend. They take no manifest of their own; the app gets its context from core.
     *
     * @var list<string>
     */
    protected array $safeExtendable = [
        'app\\domain\\plugin\\support\\baseplugin',
        'app\\domain\\plugin\\support\\modulecontroller',
    ];

    /**
     * Functions that only treat their arguments as text. An executing name passed to one of these is a word, such as
     * __('system'), not a callback.
     *
     * @var list<string>
     */
    protected array $textFunctions = [
        '__', 'trans', 'trans_choice', 'e', 'sprintf', 'vsprintf', 'printf', 'in_array', 'array_search',
        'str_contains', 'str_starts_with', 'str_ends_with', 'str_replace', 'str_ireplace', 'strpos', 'stripos',
        'strcmp', 'strcasecmp', 'strtolower', 'strtoupper', 'ucfirst', 'ucwords', 'implode', 'explode',
        'json_encode', 'htmlspecialchars', 'preg_match', 'preg_quote', 'array_key_exists', 'strlen',
        'mb_strtolower', 'mb_strtoupper', 'compact',
    ];

    /** @var list<string> */
    protected array $forbiddenSubstrings = [
        'Illuminate\\',
        'App\\Http\\',
        'App\\Models\\',
        'App\\Providers\\',
        'DB::',
        'Artisan::',
        'File::',
        'Storage::',
        '$_GET',
        '$_POST',
        '$_REQUEST',
        '$_COOKIE',
        '$_SERVER',
        '$_ENV',
        '$_FILES',
        '$_SESSION',
        '$GLOBALS',
        'new PDO',
        'ReflectionClass',
        'ReflectionFunction',
        'ReflectionMethod',
        'ReflectionObject',
    ];

    public function assertSafeTree(string $root, PluginManifest $manifest): void
    {
        $phpFiles = 0;
        foreach (File::allFiles($root) as $file) {
            $rel = str_replace('\\', '/', $file->getRelativePathname());
            if (str_contains($rel, '..')) {
                throw ValidationException::withMessages(['zip' => 'Unsafe path in the app zip.']);
            }
            $ext = strtolower($file->getExtension());
            if ($this->isDirectoryGuard($file->getFilename(), (string) File::get($file->getPathname()))) {
                continue;
            }
            if ($ext === '' || ! in_array($ext, $this->allowed, true)) {
                throw ValidationException::withMessages(['zip' => 'Remove .'.$ext.' files. Apps may only ship declared static types plus PHP under src/.']);
            }
            if (in_array($ext, ['js', 'mjs'], true)) {
                if ($manifest->type === 'safe' && ! str_starts_with($rel, 'assets/')) {
                    throw ValidationException::withMessages(['zip' => 'JavaScript is only allowed under assets/ on this app own pages.']);
                }
                if ($manifest->type === 'safe' && ! $manifest->can('admin.assets') && ! $manifest->can('storefront.pages')) {
                    throw ValidationException::withMessages(['zip' => 'Safe apps cannot ship JavaScript unless they declare admin.assets or storefront.pages.']);
                }
                $this->assertJs((string) File::get($file->getPathname()), $rel);
            }
            if ($ext === 'php') {
                $phpFiles++;
                if (! str_starts_with($rel, 'src/')) {
                    throw ValidationException::withMessages(['zip' => 'PHP is only allowed under src/.']);
                }
                $this->assertPhp((string) File::get($file->getPathname()), $rel, $manifest);
            }
        }
        if ($phpFiles === 0 || ! is_file($root.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Plugin.php')) {
            throw ValidationException::withMessages(['zip' => 'A Safe app must include src/Plugin.php.']);
        }
        $maxPhp = (int) config('wento.apps.max_safe_php_files', 16);
        if ($manifest->type === 'safe' && $phpFiles > $maxPhp) {
            throw ValidationException::withMessages(['zip' => 'Safe apps may ship at most '.$maxPhp.' PHP files.']);
        }
        $maxCertified = (int) config('wento.apps.max_certified_php_files', 48);
        if ($manifest->type === 'certified' && $phpFiles > $maxCertified) {
            throw ValidationException::withMessages(['zip' => 'Certified apps may ship at most '.$maxCertified.' PHP files.']);
        }
    }

    public function assertPhp(string $code, string $rel, PluginManifest $manifest): void
    {
        $safe = $manifest->type !== 'certified';
        $certifiedPayment = ! $safe
            && ($manifest->can(Capabilities::PAYMENT_DRIVER)
                || $manifest->can(Capabilities::SHIPPING_DRIVER)
                || $manifest->can(Capabilities::HTTP_OUTBOUND));

        foreach ($this->forbiddenSubstrings as $needle) {
            if (str_contains($code, $needle)) {
                throw ValidationException::withMessages(['zip' => $rel.' uses a blocked API. Use the Module Context.']);
            }
        }

        if ($certifiedPayment) {
            if (preg_match('/App\\\\(?!Domain\\\\(?:Plugin|Payment|Order|Shipping|Checkout|Localization|Settings)\\\\)/', $code)) {
                throw ValidationException::withMessages(['zip' => $rel.' cannot import core App classes outside Payment/Order/Shipping/Checkout/Localization/Settings/Plugin.']);
            }
        } elseif (preg_match('/App\\\\(?!Domain\\\\Plugin\\\\)/', $code)) {
            throw ValidationException::withMessages(['zip' => $rel.' cannot import core App classes.']);
        }

        $forbiddenCalls = $this->forbiddenCalls;
        if ($certifiedPayment) {
            // Outbound HTTP must go through PluginHttp (Illuminate Http under the hood).
            // Certified drivers may write plugin-scoped logs under storage/app/plugin-logs.
            $forbiddenCalls = array_values(array_filter(
                $forbiddenCalls,
                fn ($c) => ! in_array($c, ['file_get_contents', 'fopen', 'fwrite', 'mkdir', 'unlink', 'storage_path'], true)
            ));
        }
        if ($safe) {
            $forbiddenCalls = array_merge($forbiddenCalls, $this->safeForbiddenCalls, $this->safeForbiddenHelpers);
        }
        $forbiddenCalls = array_fill_keys($forbiddenCalls, true);

        $tokens = array_values(array_filter(
            token_get_all($code),
            fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $count = count($tokens);
        $aliases = $this->importAliases($tokens);
        $closureVariables = $this->closureOnlyVariables($tokens);
        $namespaced = false;
        foreach ($tokens as $t) {
            if (is_array($t) && $t[0] === T_NAMESPACE) {
                $namespaced = true;
                break;
            }
        }
        if ($safe) {
            foreach ($aliases as $full) {
                if (str_contains($full, '\\') && ! $this->isSafeNamespace($full)) {
                    throw ValidationException::withMessages(['zip' => $rel.' cannot use '.$full.'. Safe apps use their own classes, the SDK in App\\Domain\\Plugin and PHP built-ins.']);
                }
            }
        }
        $fail = fn (string $message) => throw ValidationException::withMessages(['zip' => $rel.' '.$message]);
        $isBlocked = function (string $name) use ($forbiddenCalls, $safe): bool {
            $name = strtolower(ltrim($name, '\\'));

            return isset($forbiddenCalls[$name]) || ($safe && preg_match($this->safeForbiddenPattern, $name) === 1);
        };

        /** @var list<array{call: ?string, argument: int, start: int}> $parens open ( [ { groups, innermost last */
        $parens = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $prev = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;

            if (! is_array($token)) {
                if ($token === '`') {
                    $fail('cannot use shell backticks.');
                }
                if ($token === '(' || $token === '[' || $token === '{') {
                    $call = null;
                    if ($token === '(' && is_array($prev) && in_array($prev[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)
                        && $this->isFunctionCall($tokens, $i - 1)) {
                        $call = strtolower(ltrim($prev[1], '\\'));
                    } elseif ($token === '(' && is_array($prev) && in_array($prev[0], [T_STRING, T_VARIABLE], true)) {
                        // ->name( and ::name( : a method may take a callable too (collect()->map('system')).
                        $call = '->';
                    }
                    // Plain parentheses around part of an argument; not the parameter list of fn/function/use.
                    $transparent = $token === '(' && $call === null && $prev !== '&'
                        && ! (is_array($prev) && in_array($prev[0], [T_FN, T_FUNCTION, T_USE], true));
                    $parens[] = ['call' => $call, 'argument' => 0, 'start' => $i, 'open' => $token, 'args' => [$i + 1], 'transparent' => $transparent];
                } elseif ($token === ',' && $parens !== []) {
                    $parens[array_key_last($parens)]['argument']++;
                    $parens[array_key_last($parens)]['args'][] = $i + 1;
                } elseif (($token === ')' || $token === ']' || $token === '}') && $parens !== []) {
                    $group = array_pop($parens);
                    if ($safe && $token === ')' && $group['call'] !== null && isset($this->callbackArguments[$group['call']])) {
                        $this->assertCallbackArguments($tokens, $group, $i, $closureVariables, $isBlocked, $fail);
                    }
                    // ($expr)(...) and $list['key'](...) call whatever the expression holds.
                    if ($next === '(' && $token === ']') {
                        $fail('cannot call the result of an array lookup. Call the method directly.');
                    }
                    if ($next === '(' && $token === ')' && $this->isDynamicCallTarget($tokens, $group['start'])) {
                        $fail('cannot call the result of an expression. Call the function by name.');
                    }
                }
                if ($safe && $token === '$' && in_array($next, ['{'], true)) {
                    $fail('cannot use variable variables.');
                }
                if ($token === '.' && $this->concatenatesBlockedName($tokens, $i, $isBlocked)) {
                    $fail('cannot build the name of a blocked function from strings.');
                }
                continue;
            }

            [$id, $text] = $token;

            if (in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
                $parens[] = ['call' => null, 'argument' => 0, 'start' => $i, 'open' => $id === T_ATTRIBUTE ? '[' : '{'];
                if ($safe && $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $fail('cannot use variable variables.');
                }
                continue;
            }

            if (in_array($id, [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                $fail('cannot include or eval PHP.');
            }

            if ($id === T_USE && is_array($next) && $next[0] === T_FUNCTION) {
                // use function exec as run; then run(...) would skip the name check.
                for ($j = $i + 2; $j < $count && $tokens[$j] !== ';'; $j++) {
                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                        && ! (is_array($tokens[$j - 1]) && $tokens[$j - 1][0] === T_AS)) {
                        $parts = explode('\\', $tokens[$j][1]);
                        if ($isBlocked(end($parts))) {
                            $fail('cannot import '.$tokens[$j][1].'.');
                        }
                    }
                }
            }

            if (in_array($id, [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)) {
                $lower = strtolower(ltrim($text, '\\'));
                if ($safe && $id === T_NAME_FULLY_QUALIFIED && str_contains($lower, '\\') && ! $this->isSafeNamespace($lower)
                    && ! $this->isMemberOrDeclaration($tokens, $i)) {
                    $fail('cannot use '.ltrim($text, '\\').'. Safe apps use their own classes, the SDK in App\\Domain\\Plugin and PHP built-ins.');
                }
                $member = $this->isMemberOrDeclaration($tokens, $i);

                // A real call: name( that is not ->name(, ::name(, function name( or new Name(.
                $call = $next === '(' && $this->isFunctionCall($tokens, $i);
                if ($call && $isBlocked($text)) {
                    $fail('cannot call '.ltrim($text, '\\').'.');
                }
                if ($id === T_NAME_QUALIFIED && $call) {
                    $parts = explode('\\', $lower);
                    if ($isBlocked(end($parts))) {
                        $fail('cannot call '.$text.'.');
                    }
                }

                $class = $aliases[$lower] ?? $lower;
                $short = substr($class, (int) strrpos('\\'.$class, '\\'));
                // \Process::run(), \DB::unprepared(), \App::make(): Laravel's global facade aliases. A bare name inside
                // a namespace resolves to that namespace, so only fully qualified, imported or namespace-less uses reach them.
                $classPosition = (is_array($next) && $next[0] === T_DOUBLE_COLON)
                    || (is_array($prev) && in_array($prev[0], [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF], true));
                if ($safe && ! $member && $classPosition && ! str_contains($class, '\\') && isset($this->facadeAliases()[$class])
                    && ($id === T_NAME_FULLY_QUALIFIED || isset($aliases[$lower]) || ! $namespaced)) {
                    $fail('cannot use the '.ltrim($text, '\\').' facade. Use the context passed to your app ($this->ctx).');
                }
                if ($safe && ! $member && in_array($short, $this->forbiddenClasses, true) && ! str_contains($class, 'modules\\')) {
                    $fail('cannot use '.ltrim($text, '\\').'.');
                }
                if (! $member && $class === 'closure' && is_array($next) && $next[0] === T_DOUBLE_COLON) {
                    $fail('cannot call Closure methods. Write the closure inline.');
                }

                if ($safe && ! $member && str_starts_with($class, 'app\\domain\\plugin\\') && ! in_array($class, $this->safePluginClassesAllowed, true)) {
                    $built = is_array($prev) && $prev[0] === T_NEW;
                    $extended = is_array($prev) && $prev[0] === T_EXTENDS && ! in_array($class, $this->safeExtendable, true);
                    $staticCall = is_array($next) && $next[0] === T_DOUBLE_COLON
                        && is_array($tokens[$i + 2] ?? null) && ($tokens[$i + 3] ?? null) === '(';
                    if ($built || $extended || $staticCall) {
                        $fail('cannot build or extend '.ltrim($text, '\\').'. Use the context passed to your app ($this->ctx).');
                    }
                }
                continue;
            }

            if ($id === T_ENCAPSED_AND_WHITESPACE && is_array($prev) && $prev[0] === T_START_HEREDOC
                && is_array($next) && $next[0] === T_END_HEREDOC) {
                // <<<'X' shell_exec X: a heredoc or nowdoc that only holds a function name.
                $name = strtolower(ltrim(trim($text), '\\'));
                if (preg_match('/^[a-z_][a-z0-9_]*$/', $name) === 1 && ($isBlocked($name) || in_array($name, $this->executingNames, true))) {
                    $fail('cannot name '.$name.' in a heredoc.');
                }
            }

            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $value = $this->stringValue($text);
                // ('name') and (('name')) belong to the call around them.
                $group = $this->effectiveGroup($parens);
                $name = $value === null ? '' : strtolower(ltrim($value, '\\'));
                $identifier = $name !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $name) === 1;
                $plainText = $group !== null && $group['open'] === '(' && in_array($group['call'], $this->textFunctions, true);
                if ($identifier && $group !== null && $group['open'] === '(' && $group['call'] !== null) {
                    // The literal is the whole argument, possibly in parentheses: not a word inside an arrow function.
                    $callbackSlot = isset($this->callbackArguments[$group['call']])
                        && in_array($group['argument'], (array) $this->callbackArguments[$group['call']], true)
                        && in_array($prev, ['(', ','], true) && in_array($next, [',', ')'], true);
                    if (($callbackSlot && $isBlocked($name)) || (! $plainText && in_array($name, $this->executingNames, true))) {
                        $fail('cannot pass '.$name.' as a callback.');
                    }
                }
                // $f = 'shell_exec'; then handing $f to any method that takes a callable. Safe apps may only write
                // these names as text, such as __('system').
                if ($safe && $identifier && ! $plainText && in_array($name, $this->executingNames, true)) {
                    $fail('cannot use the name '.$name.' outside of text.');
                }
                if ($next === '(') {
                    $fail('cannot call a string. Call the function by name.');
                }
                if (is_array($next) && $next[0] === T_DOUBLE_COLON) {
                    $fail('cannot call a class named by a string.');
                }
            }

            if ($id === T_VARIABLE) {
                if ($next === '(' && ! isset($closureVariables[$text])) {
                    $fail('cannot use variable functions.');
                }
                // $class::method() and $class::$property reach any class whose name the variable holds.
                $member = $tokens[$i + 2] ?? null;
                $isClassName = is_array($member) && $member[0] === T_CLASS;
                if (is_array($next) && $next[0] === T_DOUBLE_COLON && strtolower($text) !== '$this' && ! $isClassName) {
                    $fail('cannot use a class named by a variable.');
                }
                if ($safe && $prev === '$') {
                    $fail('cannot use variable variables.');
                }
                $group = $this->effectiveGroup($parens);
                if ($safe && $group !== null && $group['call'] !== null && isset($this->callbackArguments[$group['call']])
                    && in_array($group['argument'], (array) $this->callbackArguments[$group['call']], true)
                    && in_array($prev, ['(', ','], true) && in_array($next, [',', ')'], true) && ! isset($closureVariables[$text])) {
                    $fail('must pass a closure to '.$group['call'].'(), not a variable.');
                }
            }

            if ($id === T_NEW && (is_array($next) ? $next[0] === T_VARIABLE : in_array($next, ['(', '$'], true))) {
                $fail('cannot create a class named by a variable or an expression.');
            }

            if (in_array($id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $after = $tokens[$i + 2] ?? null;
                if ($next === '{') {
                    // ->{$name}(...) calls a method chosen at run time; ->{$name} = ... only sets a property.
                    $depth = 0;
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j] === '{' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                            $depth++;
                        } elseif ($tokens[$j] === '}' && --$depth === 0) {
                            break;
                        }
                    }
                    $after = $tokens[$j + 1] ?? null;
                }
                $receiver = $tokens[$i - 1] ?? null;
                $ownMethod = ! $safe && $id === T_OBJECT_OPERATOR && is_array($receiver) && $receiver[1] === '$this';
                if (($next === '{' || (is_array($next) && $next[0] === T_VARIABLE)) && $after === '(' && ! $ownMethod) {
                    $fail('cannot call a method named by a variable.');
                }
            }
        }

        if ($rel === 'src/Plugin.php') {
            if (! str_contains($code, 'BasePlugin')) {
                throw ValidationException::withMessages(['zip' => 'src/Plugin.php must extend BasePlugin.']);
            }
            $ns = 'namespace '.implode('\\', array_slice(explode('\\', $manifest->className()), 0, -1)).';';
            if (! str_contains($code, $ns) || ! preg_match('/class\s+Plugin\b/', $code)) {
                throw ValidationException::withMessages(['zip' => 'src/Plugin.php must declare '.$manifest->className().'.']);
            }
        }
    }

    public function assertJs(string $code, string $rel): void
    {
        if (preg_match('/\beval\s*\(|new\s+Function\s*\(|document\.write\s*\(|innerHTML\s*=|javascript:/i', $code)) {
            throw ValidationException::withMessages(['zip' => $rel.' contains a blocked JavaScript pattern.']);
        }
    }

    /**
     * The group a token belongs to for callback checks: plain parentheses, ('name') or ($a ?: $b), are looked through
     * to the call around them.
     *
     * @param  list<array<string, mixed>>  $parens
     * @return array<string, mixed>|null
     */
    protected function effectiveGroup(array $parens): ?array
    {
        for ($k = count($parens) - 1; $k >= 0; $k--) {
            if (! ($parens[$k]['transparent'] ?? false)) {
                return $parens[$k];
            }
        }

        return null;
    }

    /**
     * Safe apps: every callback argument of a function that calls its callback must be written out, so the scanner can
     * see what runs. Accepted: a closure or arrow function, a closure held in a variable that only ever holds closures,
     * a plain function name as a string ('trim'), a first-class callable (trim(...), $this->name(...),
     * self::name(...)), [$this, 'name'], [self::class, 'name'] and null. Named arguments and unpacking are refused,
     * as they move the callback out of the position checked here.
     *
     * @param  list<mixed>  $tokens
     * @param  array<string, mixed>  $group
     * @param  array<string, true>  $closureVariables
     */
    protected function assertCallbackArguments(array $tokens, array $group, int $close, array $closureVariables, callable $isBlocked, callable $fail): void
    {
        $call = (string) $group['call'];
        $ranges = [];
        $starts = $group['args'];
        foreach ($starts as $k => $start) {
            $end = isset($starts[$k + 1]) ? $starts[$k + 1] - 1 : $close;
            $ranges[] = array_slice($tokens, $start, max(0, $end - $start));
        }
        if (count($ranges) === 1 && $ranges[0] === []) {
            return;
        }
        // array_map(...) makes a first-class callable of the function itself.
        if (count($ranges) === 1 && count($ranges[0]) === 1 && is_array($ranges[0][0]) && $ranges[0][0][0] === T_ELLIPSIS) {
            return;
        }
        foreach ($ranges as $range) {
            $first = $range[0] ?? null;
            if (is_array($first) && $first[0] === T_ELLIPSIS) {
                $fail('cannot unpack arguments into '.$call.'().');
            }
            if (is_array($first) && $first[0] === T_STRING && ($range[1] ?? null) === ':') {
                $fail('cannot use named arguments with '.$call.'(). Pass the callback in its position.');
            }
        }
        $count = count($ranges);
        foreach ((array) $this->callbackArguments[$call] as $position) {
            $index = $position < 0 ? $count + $position : $position;
            if ($index < 0 || $index >= $count || ($position < 0 && $index === 0)) {
                continue;
            }
            if (! $this->isWrittenOutCallback($ranges[$index], $closureVariables, $isBlocked)) {
                $fail('must pass a closure, a first-class callable or a function name to '.$call.'().');
            }
        }
    }

    /**
     * @param  list<mixed>  $range  tokens of one argument
     * @param  array<string, true>  $closureVariables
     */
    protected function isWrittenOutCallback(array $range, array $closureVariables, callable $isBlocked): bool
    {
        $shape = array_map(fn ($t) => is_array($t) ? $t[0] : $t, $range);
        $first = $range[0] ?? null;
        if ($first === null) {
            return true;
        }
        if (is_array($first) && $first[0] === T_STATIC) {
            $first = $range[1] ?? null;
        }
        if (is_array($first) && in_array($first[0], [T_FUNCTION, T_FN], true)) {
            return true;
        }
        $lower = fn ($t) => is_array($t) ? strtolower(ltrim($t[1], '\\')) : '';
        if (count($range) === 1) {
            if ($shape[0] === T_VARIABLE) {
                return isset($closureVariables[$range[0][1]]) || $range[0][1] === '$this';
            }
            if ($shape[0] === T_STRING && $lower($range[0]) === 'null') {
                return true;
            }
            if ($shape[0] === T_STRING && str_starts_with($lower($range[0]), 'filter_') && $lower($range[0]) !== 'filter_callback') {
                // filter_var($x, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE): flags, not a callback.
                return true;
            }
            if ($shape[0] === T_LNUMBER) {
                return true;
            }
            if ($shape[0] === T_CONSTANT_ENCAPSED_STRING) {
                $name = strtolower(ltrim((string) $this->stringValue($range[0][1]), '\\'));

                return preg_match('/^[a-z_][a-z0-9_]*$/', $name) === 1 && ! $isBlocked($name) && ! in_array($name, $this->executingNames, true);
            }

            return false;
        }
        // name(...)
        if ($shape === [T_STRING, '(', T_ELLIPSIS, ')'] || $shape === [T_NAME_FULLY_QUALIFIED, '(', T_ELLIPSIS, ')']) {
            return ! $isBlocked($lower($range[0]));
        }
        // $this->name(...), self::name(...)
        if (count($range) === 6 && array_slice($shape, 2) === [T_STRING, '(', T_ELLIPSIS, ')']) {
            $receiver = $lower($range[0]);

            return ($receiver === '$this' && in_array($shape[1], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true))
                || (in_array($receiver, ['self', 'static', 'parent'], true) && $shape[1] === T_DOUBLE_COLON);
        }
        // [$this, 'name']
        if ($shape === ['[', T_VARIABLE, ',', T_CONSTANT_ENCAPSED_STRING, ']']) {
            return $lower($range[1]) === '$this' && preg_match('/^[a-z_][a-z0-9_]*$/i', (string) $this->stringValue($range[3][1])) === 1;
        }
        // [self::class, 'name']
        if ($shape === ['[', T_STRING, T_DOUBLE_COLON, T_CLASS, ',', T_CONSTANT_ENCAPSED_STRING, ']']) {
            return in_array($lower($range[1]), ['self', 'static'], true)
                && preg_match('/^[a-z_][a-z0-9_]*$/i', (string) $this->stringValue($range[5][1])) === 1;
        }

        return false;
    }

    /** @return array<string, true> Laravel's global class aliases (DB, Process, App, ...), lowercase. */
    protected function facadeAliases(): array
    {
        static $aliases = null;
        if ($aliases === null) {
            $names = array_keys((array) config('app.aliases', []));
            if (class_exists(\Illuminate\Support\Facades\Facade::class)) {
                $names = array_merge($names, array_keys(\Illuminate\Support\Facades\Facade::defaultAliases()->all()));
            }
            $aliases = array_fill_keys(array_map('strtolower', $names), true);
        }

        return $aliases;
    }

    /**
     * True when the name at $i is a method, property, constant or a declaration rather than a free function or class:
     * ->name, ?->name, ::name, function name, const NAME, and a named argument (name: value).
     *
     * @param  list<mixed>  $tokens
     */
    protected function isMemberOrDeclaration(array $tokens, int $i): bool
    {
        $prev = $tokens[$i - 1] ?? null;
        if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_CASE, T_GOTO], true)) {
            return true;
        }
        // fn() => ... uses T_FN, and "function &name(" puts & between.
        if ($prev === '&' && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][0] === T_FUNCTION) {
            return true;
        }
        $next = $tokens[$i + 1] ?? null;

        return $next === ':' && in_array($prev, ['(', ','], true);
    }

    /**
     * Which expression a ")(" calls. A closure written in place, (function () {...})(), is fine; anything else is not.
     *
     * @param  list<mixed>  $tokens
     */
    protected function isDynamicCallTarget(array $tokens, int $openIndex): bool
    {
        $before = $tokens[$openIndex - 1] ?? null;
        // name(...)(...) calls what a function returned, for example a factory returning a closure.
        if (is_array($before) && in_array($before[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_VARIABLE], true)) {
            return true;
        }
        $first = $tokens[$openIndex + 1] ?? null;
        if (is_array($first) && $first[0] === T_STATIC) {
            $first = $tokens[$openIndex + 2] ?? null;
        }

        return ! (is_array($first) && in_array($first[0], [T_FUNCTION, T_FN], true));
    }

    /**
     * 'sys'.'tem' and similar: the joined value of a run of string literals around this dot.
     *
     * @param  list<mixed>  $tokens
     */
    protected function concatenatesBlockedName(array $tokens, int $dot, callable $isBlocked): bool
    {
        $start = $dot - 1;
        while ($start - 2 >= 0 && ($tokens[$start - 1] ?? null) === '.' && is_array($tokens[$start - 2]) && $tokens[$start - 2][0] === T_CONSTANT_ENCAPSED_STRING) {
            $start -= 2;
        }
        $joined = '';
        for ($j = $start; $j < count($tokens); $j += 2) {
            $t = $tokens[$j];
            if (! is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING) {
                return false;
            }
            $joined .= (string) $this->stringValue($t[1]);
            if (($tokens[$j + 1] ?? null) !== '.') {
                break;
            }
        }

        return $joined !== '' && preg_match('/^\\\\?[a-z_][a-z0-9_]*$/i', $joined) === 1 && $isBlocked($joined);
    }

    /**
     * The stock index.php that only redirects a directory listing away. Matched by content, so any other code in a
     * file named index.php is still scanned.
     */
    public function isDirectoryGuard(string $filename, string $code): bool
    {
        if (strtolower($filename) !== 'index.php') {
            return false;
        }
        $guard = "<?php header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');"
            ."header('Last-Modified: '.gmdate('D, d M Y H:i:s').' GMT');"
            ."header('Cache-Control: no-store, no-cache, must-revalidate');"
            ."header('Cache-Control: post-check=0, pre-check=0', false);"
            ."header('Pragma: no-cache');"
            ."header('Location: ../');"
            .'exit;';

        return preg_replace('/\s+/', '', $code) === preg_replace('/\s+/', '', $guard);
    }

    /**
     * Variables that are only ever assigned a closure written in this file ($send = function () {...}), so calling
     * them cannot reach a blocked function.
     *
     * @param  list<mixed>  $tokens
     * @return array<string, true>
     */
    protected function closureOnlyVariables(array $tokens): array
    {
        $closures = [];
        $other = [];
        foreach ($tokens as $i => $t) {
            if (! is_array($t) || $t[0] !== T_VARIABLE) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            $isAssignment = $next === '=' || (is_array($next) && in_array($next[0], [T_COALESCE_EQUAL, T_CONCAT_EQUAL], true));
            $prev = $tokens[$i - 1] ?? null;
            // Parameters, foreach targets, list() targets and references take values this scan cannot see.
            $bound = in_array($prev, ['(', ',', '&', '['], true) || (is_array($prev) && in_array($prev[0], [T_AS, T_DOUBLE_ARROW, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_CALLABLE, T_ARRAY, T_GLOBAL, T_STATIC], true));
            if (! $isAssignment) {
                if ($bound) {
                    $other[$t[1]] = true;
                }

                continue;
            }
            $value = $tokens[$i + 2] ?? null;
            if (is_array($value) && $value[0] === T_STATIC) {
                $value = $tokens[$i + 3] ?? null;
            }
            if ($next === '=' && is_array($value) && in_array($value[0], [T_FUNCTION, T_FN], true)) {
                $closures[$t[1]] = true;
            } else {
                $other[$t[1]] = true;
            }
        }

        return array_diff_key($closures, $other);
    }

    /** Namespaces a Safe app may use: its own, the SDK, and dependency-free value libraries. */
    protected function isSafeNamespace(string $lowerClass): bool
    {
        foreach (['modules\\', 'app\\domain\\plugin\\', 'carbon\\', 'random\\'] as $prefix) {
            if (str_starts_with($lowerClass, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function stringValue(string $literal): ?string
    {
        $quote = $literal[0] ?? '';
        if (($quote !== "'" && $quote !== '"') || strlen($literal) < 2) {
            return null;
        }

        return stripcslashes(substr($literal, 1, -1));
    }

    /**
     * True when the name at $i, followed by "(", calls a function: not ->name(, ::name(, function name(, new Name(,
     * #[Name(, or a named argument.
     *
     * @param  list<mixed>  $tokens
     */
    protected function isFunctionCall(array $tokens, int $i): bool
    {
        if ($this->isMemberOrDeclaration($tokens, $i)) {
            return false;
        }
        $prev = $tokens[$i - 1] ?? null;

        if (is_array($prev) && in_array($prev[0], [T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_ATTRIBUTE, T_USE, T_NAMESPACE], true)) {
            return false;
        }

        return ! $this->insideAttribute($tokens, $i);
    }

    /** @param  list<mixed>  $tokens */
    protected function insideAttribute(array $tokens, int $i): bool
    {
        $depth = 0;
        for ($j = $i - 1; $j >= 0; $j--) {
            $t = $tokens[$j];
            if ($t === ']' || $t === ')') {
                $depth++;
            } elseif ($t === '[' || $t === '(') {
                if ($depth === 0) {
                    return false;
                }
                $depth--;
            } elseif (is_array($t) && $t[0] === T_ATTRIBUTE) {
                if ($depth === 0) {
                    return true;
                }
                $depth--;
            } elseif ($t === ';' || $t === '{' || $t === '}') {
                return false;
            }
        }

        return false;
    }

    /**
     * Top-level imports (use Foo\Bar; use Foo\Bar as Baz; use Foo\{Bar, Baz as Qux};) as lowercase alias => class.
     *
     * @param  list<mixed>  $tokens
     * @return array<string, string>
     */
    protected function importAliases(array $tokens): array
    {
        $aliases = [];
        $depth = 0;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;

                continue;
            }
            if ($t === '}') {
                $depth--;

                continue;
            }
            // Inside a class "use" imports a trait, and after a closure it binds variables.
            if ($depth > 0 || ! is_array($t) || $t[0] !== T_USE) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if (is_array($next) && in_array($next[0], [T_FUNCTION, T_CONST], true)) {
                continue;
            }
            $prefix = '';
            for ($j = $i + 1; $j < $count && $tokens[$j] !== ';'; $j++) {
                $name = $tokens[$j];
                if ($name === '}') {
                    $prefix = '';

                    continue;
                }
                if (! is_array($name) || ! in_array($name[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $full = strtolower(ltrim($name[1], '\\'));
                if (is_array($tokens[$j + 1] ?? null) && $tokens[$j + 1][0] === T_NS_SEPARATOR && ($tokens[$j + 2] ?? null) === '{') {
                    $prefix = $full.'\\';
                    $j += 2;

                    continue;
                }
                $full = $prefix.$full;
                $alias = substr($full, (int) strrpos('\\'.$full, '\\'));
                if (is_array($tokens[$j + 1] ?? null) && $tokens[$j + 1][0] === T_AS && is_array($tokens[$j + 2] ?? null)) {
                    $alias = strtolower($tokens[$j + 2][1]);
                    $j += 2;
                }
                $aliases[$alias] = $full;
            }
        }

        return $aliases;
    }
}
