<?php

declare(strict_types=1);

/**
 * Bootstrap for the module's pure unit tests: a minimal PSR-4 autoloader for Printess\PrintessEditor\ mapped to the
 * module root, so the PURE classes can be tested without a Magento installation. Classes that depend on Magento are
 * intentionally not loadable here.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Printess\\PrintessEditor\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/**
 * Pure classes write their messages through Magento's __() so they can be translated. Without Magento, render them
 * the way Magento's placeholder renderer does when no translation is loaded: %1, %2, … (or %name) are replaced by the
 * arguments and the English text is returned.
 */
if (!function_exists('__')) {
    function __(...$argc): string
    {
        $text = (string) array_shift($argc);
        if (isset($argc[0]) && is_array($argc[0])) {
            $argc = $argc[0];
        }
        $pairs = [];
        foreach ($argc as $key => $value) {
            $pairs['%' . (is_int($key) ? $key + 1 : $key)] = (string) $value;
        }
        krsort($pairs, SORT_NATURAL); // %10 before %1
        return strtr($text, $pairs);
    }
}
