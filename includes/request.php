<?php

/** Tolak payload POST berbentuk array; formulir aplikasi memakai field scalar. */
function jknPostHasInvalidShape(): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return false;
    }

    foreach ($_POST as $value) {
        if (!is_string($value)) {
            return true;
        }
    }

    return false;
}

/** Ambil parameter query string hanya jika nilainya berupa string scalar. */
function jknQueryString(string $key, string $default = '', int $maxLength = 255): string
{
    $value = $_GET[$key] ?? null;
    if (!is_string($value)) {
        return $default;
    }

    $value = trim($value);
    if (strlen($value) > $maxLength) {
        return $default;
    }

    return $value;
}

/** Ambil integer positif atau gunakan nilai default bila parameter rusak. */
function jknQueryInt(string $key, int $default = 0, int $minimum = 0): int
{
    $value = $_GET[$key] ?? null;
    if (is_int($value)) {
        return $value >= $minimum ? $value : $default;
    }
    if (!is_string($value) || $value === '') {
        return $default;
    }

    $parsed = filter_var($value, FILTER_VALIDATE_INT);
    return $parsed !== false && $parsed >= $minimum ? $parsed : $default;
}

/** Terima hanya tanggal kalender yang tepat dalam format YYYY-MM-DD. */
function jknQueryDate(string $key, string $default): string
{
    $value = jknQueryString($key, '', 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $default;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        !$date
        || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        return $default;
    }

    return $value;
}
