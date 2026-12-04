<?php

declare(strict_types=1);

namespace App;

final class PortalText
{
    public static function repair(string $value): string
    {
        // Una secuencia UTF-8 leída como Windows-1252 o Latin-1 deja estos caracteres.
        $byte = '[\x{0080}-\x{00BF}€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ]';
        $pattern = '/[\x{00C2}-\x{00DF}]' . $byte . '|[\x{00E0}-\x{00EF}]' . $byte
            . '{2}|[\x{00F0}-\x{00F4}]' . $byte . '{3}/u';

        for ($pass = 0; $pass < 3; $pass++) {
            $repaired = preg_replace_callback($pattern, static function (array $match): string {
                foreach (['Windows-1252', 'ISO-8859-1'] as $encoding) {
                    $decoded = @iconv('UTF-8', $encoding, $match[0]);
                    if ($decoded !== false && mb_check_encoding($decoded, 'UTF-8')) {
                        return $decoded;
                    }
                }
                return $match[0];
            }, $value);
            if ($repaired === null || $repaired === $value) {
                break;
            }
            $value = $repaired;
        }

        return $value;
    }

    public static function searchVariants(string $value): array
    {
        $variants = [$value];
        if (preg_match('/[^\x00-\x7F]/u', $value) === 1) {
            $variants[] = self::repair($value);
            // El listado corrige al mostrar, pero la consulta compara con el texto almacenado.
            foreach ([$value, mb_strtoupper($value, 'UTF-8'), mb_strtolower($value, 'UTF-8')] as $text) {
                foreach (['Windows-1252', 'ISO-8859-1'] as $encoding) {
                    $variants[] = mb_convert_encoding($text, 'UTF-8', $encoding);
                }
            }
        }
        return array_values(array_unique($variants));
    }

    public static function repairValues(array $values): array
    {
        array_walk_recursive($values, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::repair($value);
            }
        });
        return $values;
    }
}
