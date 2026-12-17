<?php
/**
 * Regenerates Printess/PrintessEditor/i18n/en_US.csv and reports what the other locale files are missing.
 *
 * Usage (from the repository root):
 *   php tools/i18n-update.php <magento-root>
 *
 * <magento-root> is a Magento install that has the module (app/code/Printess/PrintessEditor). The script runs
 *   bin/magento i18n:collect-phrases <module dir> -o <tmp file>
 * against the module in this repository and adds the phrases Magento's collector cannot see because they reach
 * __() through a constant or a database value: product attribute labels and notes (shown in the admin product
 * form), the order statuses, the production status labels of the admin order view, the default message of an
 * order copy and the email template names.
 *
 * en_US.csv is rewritten (sorted, every phrase mapped to itself). Other locale files are not changed: the script
 * lists their missing phrases (to translate and add) and stale phrases (no longer used; delete them).
 */

declare(strict_types=1);

$magentoRoot = rtrim($argv[1] ?? '', '/');
if ($magentoRoot === '' || !is_file($magentoRoot . '/bin/magento')) {
    fwrite(STDERR, "Usage: php tools/i18n-update.php <magento-root>\n");
    exit(2);
}
$module  = dirname(__DIR__) . '/Printess/PrintessEditor';
$i18nDir = $module . '/i18n';

// 1. Magento's own collector.
$tmp = tempnam(sys_get_temp_dir(), 'printess-i18n') . '.csv';
$cmd = sprintf(
    '%s %s i18n:collect-phrases %s -o %s 2>&1',
    escapeshellarg(PHP_BINARY),
    escapeshellarg($magentoRoot . '/bin/magento'),
    escapeshellarg($module),
    escapeshellarg($tmp)
);
exec($cmd, $output, $code);
if ($code !== 0 || !is_file($tmp)) {
    fwrite(STDERR, "i18n:collect-phrases failed:\n" . implode("\n", $output) . "\n");
    exit(1);
}
$phrases = array_column(readCsv($tmp), 0);
unlink($tmp);

// 2. Phrases that reach __() through constants or the database.
foreach (glob($module . '/Setup/Patch/Data/*.php') as $file) {
    $phrases = array_merge($phrases, stringsAfter($file, ['label', 'note'], [], ['NOTE']));
}
$phrases = array_merge(
    $phrases,
    stringsAfter($module . '/Block/Adminhtml/Order/View/Tab/Production.php', [], ['STATUS_LABELS', 'PARTNER_STATE_LABELS']),
    ['Unknown (%1)'],
    stringsAfter($module . '/Model/Production/OrderStage.php', [], ['LABELS', 'STOREFRONT_LABELS']),
    stringsAfter($module . '/Model/Production/OrderReproductionService.php', [], [], ['DEFAULT_MESSAGE'])
);
preg_match_all('/label="([^"]+)"/', (string) file_get_contents($module . '/etc/email_templates.xml'), $m);
$phrases = array_values(array_unique(array_merge($phrases, $m[1])));
usort($phrases, static fn (string $a, string $b): int => [strtolower($a), $a] <=> [strtolower($b), $b]);

// 3. Write en_US.csv.
$fh = fopen($i18nDir . '/en_US.csv', 'wb');
foreach ($phrases as $phrase) {
    $quoted = '"' . str_replace('"', '""', $phrase) . '"'; // every field quoted, like i18n:collect-phrases
    fwrite($fh, $quoted . ',' . $quoted . "\n");
}
fclose($fh);
echo 'en_US.csv: ' . count($phrases) . " phrases\n";

// 4. Report on the other locales.
$wanted = array_flip($phrases);
foreach (glob($i18nDir . '/*.csv') as $file) {
    if (basename($file) === 'en_US.csv') {
        continue;
    }
    $have    = array_column(readCsv($file), 1, 0);
    $missing = array_diff_key($wanted, $have);
    $stale   = array_diff_key($have, $wanted);
    printf("%s: %d missing, %d stale\n", basename($file), count($missing), count($stale));
    foreach (array_keys($missing) as $phrase) {
        echo "  + $phrase\n";
    }
    foreach (array_keys($stale) as $phrase) {
        echo "  - $phrase\n";
    }
}

/** @return list<array{0: string, 1?: string}> */
function readCsv(string $file): array
{
    $rows = [];
    $fh = fopen($file, 'rb');
    while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
        if ($row !== [null]) {
            $rows[] = $row;
        }
    }
    fclose($fh);
    return $rows;
}

/**
 * String values (literals joined with ".") in $file: after the array keys in $keys, inside the array constants in
 * $arrayConsts, and of the scalar constants in $scalarConsts.
 *
 * @return list<string>
 */
function stringsAfter(string $file, array $keys, array $arrayConsts, array $scalarConsts = []): array
{
    $t = token_get_all((string) file_get_contents($file));
    $n = count($t);
    $read = static function (int &$i) use ($t, $n): ?string {
        $out = null;
        for (; $i < $n; $i++) {
            $x = $t[$i];
            if (is_array($x) && in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($x) && $x[0] === T_CONSTANT_ENCAPSED_STRING) {
                $out .= stripcslashes(substr($x[1], 1, -1));
                continue;
            }
            if ($x === '.') {
                continue;
            }
            break;
        }
        return $out;
    };
    $res = [];
    $const = null;
    for ($i = 0; $i < $n; $i++) {
        $x = $t[$i];
        if (is_array($x) && $x[0] === T_CONST) {
            for ($j = $i + 1; $j < $n && !(is_array($t[$j]) && $t[$j][0] === T_STRING); $j++);
            $const = $t[$j][1] ?? null;
            if (in_array($const, $scalarConsts, true)) {
                for ($k = $j; $k < $n && $t[$k] !== '='; $k++);
                $k++;
                if (($v = $read($k)) !== null) {
                    $res[] = $v;
                }
            }
        } elseif ($x === ';') {
            $const = null;
        } elseif (is_array($x) && $x[0] === T_DOUBLE_ARROW) {
            for ($k = $i - 1; is_array($t[$k]) && $t[$k][0] === T_WHITESPACE; $k--);
            $key = is_array($t[$k]) && $t[$k][0] === T_CONSTANT_ENCAPSED_STRING ? substr($t[$k][1], 1, -1) : null;
            if (($key !== null && in_array($key, $keys, true)) || in_array($const, $arrayConsts, true)) {
                $k = $i + 1;
                if (($v = $read($k)) !== null) {
                    $res[] = $v;
                }
            }
        }
    }
    return $res;
}
