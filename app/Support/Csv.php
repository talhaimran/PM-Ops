<?php

namespace App\Support;

class Csv
{
    /** Names, titles and emails are user input: a leading =, +, - or @ (also full-width ＝ ＋ － ＠, or tab, CR or LF) would run as a spreadsheet formula. */
    public static function cell(?string $value): string
    {
        return $value !== null && preg_match('/^[=+\-@\t\r\n＝＋－＠]/u', $value) ? "'{$value}" : (string) $value;
    }
}
