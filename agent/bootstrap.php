<?php

/*
 * Standalone autoloader: the agent needs only PHP 8.5 with curl, mbstring, iconv and pdo_sqlite.
 * It does not load Laravel or Composer packages, so it can be copied to the venue PC on its own.
 */
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'PiliAgent\\')) {
        $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen('PiliAgent\\'))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
