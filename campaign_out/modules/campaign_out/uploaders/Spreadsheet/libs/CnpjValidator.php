<?php

class CnpjValidator
{
    public static function normalize($raw)
    {
        return preg_replace('/\D+/', '', (string)$raw);
    }

    public static function isValid($raw)
    {
        $digits = self::normalize($raw);
        if (strlen($digits) !== 14) {
            return false;
        }
        if (preg_match('/^(\d)\1+$/', $digits)) {
            return false;
        }

        $weights1 = array(5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2);
        $weights2 = array(6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2);

        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int)$digits[$i] * $weights1[$i];
        }
        $remainder = $sum % 11;
        $digit1 = ($remainder < 2) ? 0 : 11 - $remainder;
        if ((int)$digits[12] !== $digit1) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 13; $i++) {
            $sum += (int)$digits[$i] * $weights2[$i];
        }
        $remainder = $sum % 11;
        $digit2 = ($remainder < 2) ? 0 : 11 - $remainder;

        return (int)$digits[13] === $digit2;
    }

    public static function formatForStorage($raw)
    {
        $digits = self::normalize($raw);
        return self::isValid($digits) ? $digits : null;
    }
}
