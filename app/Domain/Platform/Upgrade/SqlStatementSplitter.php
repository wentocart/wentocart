<?php

namespace App\Domain\Platform\Upgrade;

/**
 * Splits a MySQL dump (mysqldump or the WentoCart PHP dump) into statements.
 *
 * Semicolons inside quoted values, backtick names and comments do not end a statement, comment lines in
 * front of a statement are dropped instead of hiding it, MySQL's executable comments are kept, and
 * DELIMITER blocks (triggers, routines) are honoured.
 *
 * public/wento-recovery.php has its own copy (wento_recovery_split_sql), because it must work when app/ is
 * broken. Keep the two in step; SqlStatementSplitterTest checks they agree.
 */
final class SqlStatementSplitter
{
    /**
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $out = [];
        $current = '';
        $delimiter = ';';
        $len = strlen($sql);
        $i = 0;
        $lineStart = true;

        while ($i < $len) {
            if ($lineStart && trim($current) === '' && preg_match('/\GDELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/Ai', $sql, $m, 0, $i)) {
                $delimiter = $m[1];
                $i += strlen($m[0]);
                $current = '';

                continue;
            }
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($c === "'" || $c === '"' || $c === '`') {
                $end = $i + 1;
                while ($end < $len) {
                    if ($sql[$end] === '\\' && $c !== '`') {
                        $end += 2;

                        continue;
                    }
                    if ($sql[$end] === $c) {
                        if (($sql[$end + 1] ?? '') === $c) {
                            $end += 2;

                            continue;
                        }

                        break;
                    }
                    $end++;
                }
                $current .= substr($sql, $i, $end - $i + 1);
                $i = $end + 1;
                $lineStart = false;

                continue;
            }
            if (($c === '-' && $next === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true)) || $c === '#') {
                $eol = strpos($sql, "\n", $i);
                $i = $eol === false ? $len : $eol + 1;
                $lineStart = true;

                continue;
            }
            if ($c === '/' && $next === '*') {
                $close = strpos($sql, '*/', $i + 2);
                $close = $close === false ? $len : $close + 2;
                if (($sql[$i + 2] ?? '') === '!') {
                    $current .= substr($sql, $i, $close - $i);
                } else {
                    $current .= ' ';
                }
                $i = $close;
                $lineStart = false;

                continue;
            }
            if (substr_compare($sql, $delimiter, $i, strlen($delimiter)) === 0) {
                $statement = trim($current);
                if ($statement !== '') {
                    $out[] = $statement;
                }
                $current = '';
                $i += strlen($delimiter);
                $lineStart = false;

                continue;
            }
            $current .= $c;
            $lineStart = $c === "\n";
            $i++;
        }
        $statement = trim($current);
        if ($statement !== '') {
            $out[] = $statement;
        }

        return $out;
    }
}
