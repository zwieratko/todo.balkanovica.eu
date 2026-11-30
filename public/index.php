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
    <link rel="stylesheet" href="/assets/css/app.css">
  </head>
  <body>
    <main id="app">
      <noscript>
        <section class="shell">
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
