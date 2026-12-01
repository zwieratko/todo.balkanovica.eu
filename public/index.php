<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;
use App\I18n;
use App\Response;

$hstsEnabled = false;
try {
    $config = Config::load();
    $hstsEnabled = $config->hstsEnabled();
} catch (\Throwable) {
    // Allow rendering the landing shell even before config.php is created.
}

$title = htmlspecialchars(I18n::t('app.title'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$description = htmlspecialchars(I18n::t('app.description'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$heading = htmlspecialchars(I18n::t('app.heading'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$noscript = htmlspecialchars(I18n::t('app.noscript'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$html = <<<HTML
<!doctype html>
<html lang="sk">
  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>{$title}</title>
    <meta name="description" content="{$description}">
    <meta name="theme-color" content="#3fb1d1" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0d1117" media="(prefers-color-scheme: dark)">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="{$title}">
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/assets/icons/icon.svg">
    <link rel="icon" type="image/png" sizes="192x192" href="/assets/icons/icon-192.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/assets/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="/assets/css/app.css">
  </head>
  <body>
    <main id="app">
      <noscript>
        <section class="auth-shell">
          <h1>{$heading}</h1>
          <p class="alert alert-error">{$noscript}</p>
        </section>
      </noscript>
    </main>
    <script type="module" src="/assets/js/app.js"></script>
  </body>
</html>
HTML;

$isHead = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD';
Response::html($html, 200)
    ->withSecurityHeaders($hstsEnabled)
    ->send($isHead);
