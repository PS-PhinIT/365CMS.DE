<?php
/**
 * Webhook-Empfänger der Suite `release-4.3.0` (4.3.0, W5.2), für den eingebauten PHP-Server: prüft
 * `v1=HMAC-SHA256(Geheimnis, Zeitstempel.Body)` und das Alter des Zeitstempels wie ein Kunde und protokolliert jede Anfrage
 * als JSON-Zeile in `WH_LOG` (Zustell-ID, Ereignis, Signatur gültig, Body). Antwort 204 bzw. 401.
 */

declare(strict_types=1);

$body = (string) file_get_contents('php://input');
$timestamp = (int) ($_SERVER['HTTP_X_365CMS_TIMESTAMP'] ?? 0);
$expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, (string) getenv('WH_SECRET'));
$valid = hash_equals($expected, (string) ($_SERVER['HTTP_X_365CMS_SIGNATURE'] ?? '')) && abs(time() - $timestamp) < 300;
file_put_contents((string) getenv('WH_LOG'), json_encode([
    'path' => $_SERVER['REQUEST_URI'] ?? '',
    'id' => $_SERVER['HTTP_X_365CMS_DELIVERY'] ?? '',
    'event' => $_SERVER['HTTP_X_365CMS_EVENT'] ?? '',
    'valid' => $valid,
    'body' => $body,
]) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($valid ? 204 : 401);
