<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('Europe/Warsaw');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; connect-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['httponly'=>true, 'samesite'=>'Strict', 'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
require __DIR__.'/functions.php';
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
try {
    $c = require __DIR__.'/../config/database.php';
    $db = new PDO('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$c['name'].';charset=utf8mb4', $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    set_exception_handler(function(Throwable $e): void {
        error_log((string)$e);
        http_response_code(500);
        echo '<h1>Nie udało się odczytać danych.</h1><p>Sprawdź strukturę bazy i dziennik błędów Apache. <a href="index.php">Wróć</a></p>';
    });
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(503);
    exit('<h1>Brak połączenia z bazą.</h1><p>Uruchom bazę w XAMPP i sprawdź config/database.php. Szczegóły są w dzienniku błędów Apache.</p>');
}
