<?php
declare(strict_types=1);

/**
 * ZPPSU SHS Portal - PHP/MySQL API front controller.
 * All /api/* requests are rewritten here by the root .htaccess.
 */
require __DIR__ . '/src/bootstrap.php';

App::handle();
