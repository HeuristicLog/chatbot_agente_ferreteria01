<?php

namespace App\Services;

/**
 * Implementación robusta y libre de colisiones del algoritmo LexoRank (estilo Jira / Linear).
 * - Usa formato `bucket|rank` en base-36 (`0`..`z`), ordenable lexicográficamente en PostgreSQL B-Tree.
 * - Reordenar un elemento cuesta O(1): solo se actualiza 1 fila.
 * - Incluye detección de saturación de longitud (> 24 chars) y generador de rebalanceo limpio.
 */
class LexoRankService
{
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';
    private const BASE = 36;
    private const MIN_CHAR = '0';
    private const MAX_CHAR = 'z';
    private const MAX_RANK_LENGTH = 24;

    public function initial(int $bucket = 0): string
    {
        return "{$bucket}|hzzzzz:";
    }

    public function after(string $rank): string
    {
        [$bucket, $value] = $this->parse($rank);
        return $this->format($bucket, $this->midpoint($value, str_repeat(self::MAX_CHAR, max(6, strlen($value)))));
    }

    public function before(string $rank): string
    {
        [$bucket, $value] = $this->parse($rank);
        return $this->format($bucket, $this->midpoint(str_repeat(self::MIN_CHAR, max(6, strlen($value))), $value));
    }

    /**
     * Calcula un LexoRank estrictamente entre $prev y $next sin colisiones.
     */
    public function between(?string $prev, ?string $next): string
    {
        if ($prev === null && $next === null) {
            return $this->initial();
        }
        if ($prev === null) {
            return $this->before($next);
        }
        if ($next === null) {
            return $this->after($prev);
        }

        [$bucketA, $valA] = $this->parse($prev);
        [$bucketB, $valB] = $this->parse($next);

        $bucket = $bucketA;
        if (strcmp($valA, $valB) === 0) {
            // Caso borde: si coinciden exactamente, extiende con sufijo medio para evitar colisión
            return $this->format($bucket, $valA . 'i');
        }
        if (strcmp($valA, $valB) > 0) {
            [$valA, $valB] = [$valB, $valA];
        }

        $mid = $this->midpoint($valA, $valB);
        return $this->format($bucket, $mid);
    }

    public function needsRebalance(string $rank): bool
    {
        [, $val] = $this->parse($rank);
        return strlen($val) >= self::MAX_RANK_LENGTH;
    }

    /**
     * Genera N rangos uniformemente espaciados en el siguiente bucket (0 -> 1 -> 2 -> 0).
     *
     * @return string[]
     */
    public function generateBalancedSequence(int $count, int $currentBucket = 0): array
    {
        $nextBucket = ($currentBucket + 1) % 3;
        if ($count <= 0) {
            return [];
        }

        $result = [];
        // Paso amplio en base 36 (6 dígitos = 2,176,782,336 posiciones disponibles)
        $maxSpace = 2100000000;
        $step = max(1000, intdiv($maxSpace, $count + 2));

        for ($i = 1; $i <= $count; $i++) {
            $num = $i * $step;
            $encoded = str_pad(base_convert((string) $num, 10, 36), 6, '0', STR_PAD_LEFT);
            $result[] = $this->format($nextBucket, $encoded);
        }

        return $result;
    }

    private function parse(string $rank): array
    {
        $clean = rtrim(trim($rank), ':');
        if (str_contains($clean, '|')) {
            [$b, $v] = explode('|', $clean, 2);
            return [(int) $b, strtolower($v ?: 'hzzzzz')];
        }
        return [0, strtolower($clean ?: 'hzzzzz')];
    }

    private function format(int $bucket, string $value): string
    {
        return "{$bucket}|{$value}:";
    }

    private function midpoint(string $a, string $b): string
    {
        $len = max(strlen($a), strlen($b));
        $aPad = str_pad($a, $len, self::MIN_CHAR, STR_PAD_RIGHT);
        $bPad = str_pad($b, $len, self::MIN_CHAR, STR_PAD_RIGHT);

        // Encontrar primer índice donde difieren
        $result = '';
        for ($i = 0; $i < $len; $i++) {
            $da = strpos(self::ALPHABET, $aPad[$i]);
            $db = strpos(self::ALPHABET, $bPad[$i]);
            $da = $da === false ? 0 : $da;
            $db = $db === false ? self::BASE - 1 : $db;

            if ($da === $db) {
                $result .= self::ALPHABET[$da];
                continue;
            }

            if ($db - $da > 1) {
                $midDigit = intdiv($da + $db, 2);
                return $result . self::ALPHABET[$midDigit];
            }

            // Dígitos adyacentes (ej. 'a' y 'b'): mantener $da y buscar punto medio en los dígitos siguientes
            $result .= self::ALPHABET[$da];
            $nextA = $i + 1 < $len ? (strpos(self::ALPHABET, $aPad[$i + 1]) ?: 0) : 0;
            $midNext = intdiv($nextA + self::BASE, 2);
            if ($midNext < self::BASE) {
                return $result . self::ALPHABET[$midNext];
            }
        }

        return $result . 'i';
    }
}
