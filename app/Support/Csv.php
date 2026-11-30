<?php

namespace App\Support;

class Csv
{
    /** Names, titles and emails are user input: a leading =, +, - or @ (or tab or CR) would run as a spreadsheet formula. */
    public static function cell(?string $value): string
    {
        return $value !== null && preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : (string) $value;
    }
}
