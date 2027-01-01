<?php

/**
 * The tests run inside an existing Craft install that has this plugin and CKEditor installed. Every test rolls back
 * what it wrote to the database.
 *
 * Set CRAFT_TEST_PATH to the root of the install.
 */

$root = getenv('CRAFT_TEST_PATH') ?: dirname(__DIR__, 2) . '/site';

if (!is_file("$root/bootstrap.php")) {
    fwrite(STDERR, "No Craft install found at $root. Set CRAFT_TEST_PATH.\n");
    exit(1);
}

require "$root/bootstrap.php";
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

// Let PHPUnit report errors instead of Craft
Craft::$app->getErrorHandler()->unregister();

require __DIR__ . '/integration/TestCase.php';
