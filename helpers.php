<?php
declare(strict_types=1);

/** JavaScript-like truthiness (strings such as "0" are truthy, empty arrays are truthy). */
function js_truthy($v): bool
{
    if ($v === null || $v === false) {
        return false;
    }
    if (is_int($v)) {
        return $v !== 0;
    }
    if (is_float($v)) {
        return !is_nan($v) && $v != 0.0;
    }
    if (is_string($v)) {
        return $v !== '';
    }
    return true;
}

function js_falsy($v): bool
{
    return !js_truthy($v);
}

/** JavaScript `a || b`. */
function js_or($v, $default)
{
    return js_truthy($v) ? $v : $default;
}

/** ECMAScript Number::toString for finite doubles. */
function js_number_to_string(float $v): string
{
    if (is_nan($v)) {
        return 'NaN';
    }
    if (is_infinite($v)) {
        return $v > 0 ? 'Infinity' : '-Infinity';
    }
    if ($v == 0.0) {
        return '0';
    }
    $encoded = json_encode($v);
    if (!is_string($encoded)) {
        return (string) $v;
    }
    $negative = str_starts_with($encoded, '-');
    if ($negative) {
        $encoded = substr($encoded, 1);
    }
    $exp = 0;
    if (preg_match('/^([^eE]+)[eE]([+-]?\d+)$/', $encoded, $m)) {
        $mantissa = $m[1];
        $exp = (int) $m[2];
    } else {
        $mantissa = $encoded;
    }
    if (str_contains($mantissa, '.')) {
        [$intPart, $fracPart] = explode('.', $mantissa, 2);
    } else {
        $intPart = $mantissa;
        $fracPart = '';
    }
    $combined = $intPart . $fracPart;
    $trimmed = ltrim($combined, '0');
    $leadingZeros = strlen($combined) - strlen($trimmed);
    if ($trimmed === '') {
        return '0';
    }
    $n = $exp + strlen($intPart) - $leadingZeros;
    $digits = rtrim($trimmed, '0');
    if ($digits === '') {
        return '0';
    }
    $k = strlen($digits);
    if ($k <= $n && $n <= 21) {
        $out = $digits . str_repeat('0', $n - $k);
    } elseif (0 < $n && $n <= 21) {
        $out = substr($digits, 0, $n) . '.' . substr($digits, $n);
    } elseif (-6 < $n && $n <= 0) {
        $out = '0.' . str_repeat('0', -$n) . $digits;
    } else {
        $e = $n - 1;
        $prefix = $k === 1 ? $digits : $digits[0] . '.' . substr($digits, 1);
        $out = $prefix . 'e' . ($e >= 0 ? '+' : '-') . abs($e);
    }
    return ($negative ? '-' : '') . $out;
}

/** JavaScript String(v). */
function js_str($v): string
{
    if ($v === null) {
        return 'null';
    }
    if (is_bool($v)) {
        return $v ? 'true' : 'false';
    }
    if (is_int($v)) {
        return (string) $v;
    }
    if (is_float($v)) {
        return js_number_to_string($v);
    }
    if (is_string($v)) {
        return $v;
    }
    if (is_array($v)) {
        if (!array_is_list($v)) {
            return '[object Object]';
        }
        return implode(',', array_map(static fn($item) => $item === null ? '' : js_str($item), $v));
    }
    return '';
}

/** JavaScript whitespace trimming (String.prototype.trim). */
function js_trim($v): string
{
    $s = is_string($v) ? $v : js_str($v);
    $out = preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $s);
    return $out === null ? trim($s) : $out;
}

/** JavaScript Number(v). */
function js_num($v)
{
    if ($v === null) {
        return 0;
    }
    if (is_bool($v)) {
        return $v ? 1 : 0;
    }
    if (is_int($v) || is_float($v)) {
        return $v;
    }
    if (is_string($v)) {
        $t = js_trim($v);
        if ($t === '') {
            return 0;
        }
        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $t)) {
            return hexdec(substr($t, 2));
        }
        if (preg_match('/^0[bB][01]+$/', $t)) {
            return bindec(substr($t, 2));
        }
        if (preg_match('/^0[oO][0-7]+$/', $t)) {
            return octdec(substr($t, 2));
        }
        if (is_numeric($t)) {
            if (preg_match('/^[+-]?\d+$/', $t)) {
                $neg = $t[0] === '-';
                $digits = ltrim(ltrim($t, '+-'), '0');
                if ($digits === '') {
                    return 0;
                }
                $max = $neg ? '9223372036854775808' : '9223372036854775807';
                if (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, $max) <= 0)) {
                    return (int) $t;
                }
                return (float) $t;
            }
            return (float) $t;
        }
        if ($t === 'Infinity' || $t === '+Infinity') {
            return INF;
        }
        if ($t === '-Infinity') {
            return -INF;
        }
        return NAN;
    }
    if (is_array($v)) {
        return js_num(js_str($v));
    }
    return NAN;
}

/** JavaScript Math.max (NaN propagates). */
function js_max(...$values)
{
    $max = null;
    foreach ($values as $v) {
        if (is_float($v) && is_nan($v)) {
            return NAN;
        }
        if ($max === null || $v > $max) {
            $max = $v;
        }
    }
    return $max;
}

/** JavaScript Math.min (NaN propagates). */
function js_min(...$values)
{
    $min = null;
    foreach ($values as $v) {
        if (is_float($v) && is_nan($v)) {
            return NAN;
        }
        if ($min === null || $v < $min) {
            $min = $v;
        }
    }
    return $min;
}

/** JavaScript String.length (UTF-16 code units). */
function js_strlen(string $s): int
{
    return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
}

/** Integer coercion that mirrors SQL LIMIT usage of Number(x) || fallback. */
function js_int($v): int
{
    $n = js_num($v);
    if (is_float($n) && (is_nan($n) || is_infinite($n))) {
        return 0;
    }
    return (int) $n;
}

function js_num_or($v, $fallback)
{
    $n = js_num($v);
    if (is_float($n) && (is_nan($n) || is_infinite($n))) {
        return $fallback;
    }
    return js_truthy($n) ? $n : $fallback;
}

/** JavaScript Math.round(x) for non-negative numbers (Grade/percentage math). */
function js_round($x, int $precision = 0)
{
    $x = (float) $x;
    if ($precision === 0) {
        return floor($x + 0.5);
    }
    $factor = 10 ** $precision;
    return floor($x * $factor + 0.5) / $factor;
}

/** Make sure a value is an integer-looking numeric id (used for subject access checks). */
function is_positive_integer_value($v): bool
{
    if (is_int($v)) {
        return $v >= 1;
    }
    if (is_float($v)) {
        return !is_nan($v) && !is_infinite($v) && floor($v) == $v && $v >= 1;
    }
    return false;
}
