<?php
declare(strict_types=1);

// Keeps the translation catalogs in step with the templates: every phrase passed to tr()/th()/thHtml()
// exists in the German source catalog, nothing in it is unused, and every catalog keeps its key's placeholders.
//
//   php tests/translations_test.php           check
//   php tests/translations_test.php --update  rewrite translations/de.php from the phrases the templates use

$root = dirname(__DIR__);
$update = in_array('--update', $argv, true);
$failures = [];
$fail = function (string $message) use (&$failures): void { $failures[] = $message; };

/**
 * Constants whose values are option labels. Constants cannot call tr(), so templates translate them with
 * th($label) while looping over the constant; their values count as catalog phrases.
 */
const PHRASE_CONSTANTS = ['LIVE_VISUAL_STYLES', 'BOOKING_MODES'];
const PHRASE_VARIABLE = '$label';

/** App files that render copy. translations.php itself only forwards keys. */
function appFiles(string $root): array {
    $files = array_merge(glob($root . '/*.php'), glob($root . '/inc/*.php'));
    return array_values(array_filter($files, fn(string $f): bool => !in_array(basename($f), ['translations.php', 'config.php'], true)));
}

function nextCode(array $tokens, int $i, int $step): ?int {
    for ($j = $i + $step; isset($tokens[$j]); $j += $step) {
        if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $j;
    }
    return null;
}

function tokenText(mixed $t): string {
    return is_array($t) ? $t[1] : $t;
}

/** Token index ranges [start, end) of each top-level argument of the call whose '(' is at $open. */
function callArguments(array $tokens, int $open): array {
    $args = [];
    $depth = 0;
    $start = $open + 1;
    for ($i = $open; isset($tokens[$i]); $i++) {
        $t = tokenText($tokens[$i]);
        if (in_array($t, ['(', '[', '{'], true) || (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif (in_array($t, [')', ']', '}'], true)) {
            $depth--;
            if ($depth === 0) { $args[] = [$start, $i]; break; }
        } elseif ($t === ',' && $depth === 1) {
            $args[] = [$start, $i];
            $start = $i + 1;
        }
    }
    return $args;
}

/**
 * String literals in a token range that are phrases rather than array keys or comparison operands,
 * each with the name of the innermost call around it ('' when there is none).
 */
function phraseLiterals(array $tokens, int $from, int $to): array {
    $found = [];
    $stack = [];
    for ($i = $from; $i < $to; $i++) {
        $t = $tokens[$i];
        $text = tokenText($t);
        if ($text === '(' || $text === '[') {
            $prev = nextCode($tokens, $i, -1);
            $stack[] = $text === '[' ? '[' : ($prev !== null && is_array($tokens[$prev]) && $tokens[$prev][0] === T_STRING ? $tokens[$prev][1] : '');
            continue;
        }
        if ($text === ')' || $text === ']') { array_pop($stack); continue; }
        if (!is_array($t) || $t[0] !== T_CONSTANT_ENCAPSED_STRING || $t[1][0] !== "'") continue;
        if (end($stack) === '[') continue;
        $prev = nextCode($tokens, $i, -1);
        $next = nextCode($tokens, $i, 1);
        $comparisons = [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];
        if (($prev !== null && is_array($tokens[$prev]) && in_array($tokens[$prev][0], $comparisons, true))
            || ($next !== null && is_array($tokens[$next]) && in_array($tokens[$next][0], $comparisons, true))) continue;
        $found[] = [stripcslashes(str_replace("\\'", "'", substr($t[1], 1, -1))), $stack ? (string) end($stack) : '', $t[2]];
    }
    return $found;
}

$used = [];
$constantsFound = [];
foreach (appFiles($root) as $file) {
    $name = substr($file, strlen($root) + 1);
    $tokens = token_get_all(file_get_contents($file));
    foreach ($tokens as $i => $t) {
        if (!is_array($t) || $t[0] !== T_STRING) continue;
        $open = nextCode($tokens, $i, 1);
        if ($open === null || $tokens[$open] !== '(') continue;
        $prev = nextCode($tokens, $i, -1);
        if ($prev !== null && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true)) continue;
        $args = callArguments($tokens, $open);

        if (in_array($t[1], ['tr', 'th', 'thHtml'], true)) {
            if (!$args) continue;
            $phrases = array_filter(phraseLiterals($tokens, ...$args[0]), fn(array $p): bool => $p[1] === '');
            $first = implode('', array_map('tokenText', array_slice($tokens, $args[0][0], $args[0][1] - $args[0][0])));
            if (!$phrases && trim($first) !== PHRASE_VARIABLE) $fail("$name:{$t[2]}: {$t[1]}() needs a literal phrase so the catalog can be checked");
            foreach ($phrases as [$key]) $used[$key][] = "$name:{$t[2]}";
        }

        // flash() shows its message as-is, so every literal in it must sit inside tr().
        if ($t[1] === 'flash' && isset($args[1])) {
            foreach (phraseLiterals($tokens, ...$args[1]) as [$literal, $call, $line]) {
                if ($call !== 'tr') $fail("$name:$line: flash() message '$literal' is not passed through tr()");
            }
        }
    }

    // const NAME = ['key' => 'Label', ...]: the labels of the option-label constants are phrases.
    foreach ($tokens as $i => $t) {
        if (!is_array($t) || $t[0] !== T_STRING || !in_array($t[1], PHRASE_CONSTANTS, true)) continue;
        $prev = nextCode($tokens, $i, -1);
        if ($prev === null || !is_array($tokens[$prev]) || $tokens[$prev][0] !== T_CONST) continue;
        $constantsFound[$t[1]] = true;
        $open = nextCode($tokens, nextCode($tokens, $i, 1), 1); // the '[' after '='
        foreach (callArguments($tokens, $open) as [$from, $to]) {
            for ($j = $from; $j < $to && !(is_array($tokens[$j]) && $tokens[$j][0] === T_DOUBLE_ARROW); $j++);
            foreach (phraseLiterals($tokens, $j + 1, $to) as [$label]) $used[$label][] = "$name:{$t[2]} ({$t[1]})";
        }
    }
}

foreach (array_diff(PHRASE_CONSTANTS, array_keys($constantsFound)) as $missing) $fail("phrase constant $missing is not defined in any app file");

if ($update) {
    $keys = array_map('strval', array_keys($used));
    usort($keys, fn(string $a, string $b): int => strcasecmp($a, $b) ?: strcmp($a, $b));
    $php = "<?php\ndeclare(strict_types=1);\n\n"
        . "// German source catalog for static page copy. Dynamic workshop and participant data stays in templates.\n"
        . "// Regenerate after changing copy: php tests/translations_test.php --update\n"
        . "return [\n";
    foreach ($keys as $key) $php .= '    ' . var_export($key, true) . ' => ' . var_export($key, true) . ",\n";
    file_put_contents($root . '/translations/de.php', $php . "];\n");
    fwrite(STDOUT, "Wrote translations/de.php (" . count($keys) . " phrases).\n");
}

$source = require $root . '/translations/de.php';
foreach (array_diff_key($used, $source) as $key => $where) $fail("missing in translations/de.php: '$key' (used at {$where[0]})");
foreach (array_diff_key($source, $used) as $key => $_) $fail("unused in translations/de.php: '$key'");

/** Format specifiers sprintf() fills, in order; positional ones sorted so translations may reorder them. */
function placeholders(string $s): array {
    preg_match_all('/%(?:(\d+)\$)?[sd]/', $s, $m);
    $specs = $m[0];
    sort($specs);
    return $specs;
}

foreach (glob($root . '/translations/*.php') as $catalogFile) {
    $locale = basename($catalogFile, '.php');
    $catalog = require $catalogFile;
    foreach ($catalog as $key => $value) {
        $key = (string) $key;
        if (!array_key_exists($key, $source)) { $fail("$locale: '$key' is not a phrase of the German source catalog"); continue; }
        if ($locale === 'de' && $value !== $key) $fail("de: the German value must equal its key: '$key'");
        if (placeholders($value) !== placeholders($key)) $fail("$locale: placeholders differ from the key in '$key'");
        if (placeholders($key) && preg_match('/%(?!%|(?:\d+\$)?[sd])/', preg_replace('/%%/', '', $value)) === 1) {
            $fail("$locale: a literal % in a formatted phrase must be written %%: '$value'");
        }
    }
}

foreach ($source as $key => $_) {
    $key = (string) $key;
    if (!placeholders($key) && preg_match('/\p{L}/u', $key) !== 1) $fail("de: '$key' has no words; keep punctuation in the template");
    // German words that legitimately contain ae/oe/ue; anything else is likely "fuer" for "für".
    preg_match_all('/\p{L}*(?:ae|oe|ue)\p{L}*/iu', $key, $m);
    foreach ($m[0] as $word) {
        if (preg_match('/aktuel|neue|zuerst|dauer|erneuer|manuel|zuschauen/iu', $word) !== 1) {
            $fail("de: '$word' looks like an ASCII transliteration; write umlauts: '$key'");
        }
    }
}

if ($failures) {
    fwrite(STDERR, "FAIL: translation catalog\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
fwrite(STDOUT, "Translation catalog tests passed (" . count($source) . " phrases).\n");
