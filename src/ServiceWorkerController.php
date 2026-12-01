<?php

declare(strict_types=1);

namespace App;

final class ServiceWorkerController
{
    private string $cacheVersionPath;

    public function __construct(?string $cacheVersionPath = null)
    {
        $this->cacheVersionPath = $cacheVersionPath ?? (Config::appRoot() . '/var/cache-version');
    }

    public function cacheVersion(): string
    {
        if (is_file($this->cacheVersionPath) && is_readable($this->cacheVersionPath)) {
            $raw = trim((string) @file_get_contents($this->cacheVersionPath));
            if ($raw !== '' && preg_match('/^[a-zA-Z0-9._-]{1,64}$/', $raw) === 1) {
                return $raw;
            }
        }

        return 'dev-v1';
    }

    /**
     * Serve /sw.js dynamically with the current deploy cache version.
     * Caches strictly static assets; application data (/api/*, /healthz, HTML) is never cached.
     */
    public function script(): Response
    {
        $version = $this->cacheVersion();
        $cacheName = 'todo-static-' . $version;
        $encodedCacheName = json_encode($cacheName, JSON_THROW_ON_ERROR);

        $js = <<<JS
const CACHE_NAME = {$encodedCacheName};
const STATIC_ASSETS = [
  '/assets/css/app.css',
  '/assets/js/app.js',
  '/assets/js/api.js',
  '/assets/js/dates.js',
  '/assets/js/i18n.js',
  '/manifest.json',
  '/assets/icons/icon.svg',
  '/assets/icons/icon-192.png',
  '/assets/icons/icon-512.png',
  '/assets/icons/icon-maskable-512.png',
  '/assets/icons/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then((cache) => cache.addAll(STATIC_ASSETS))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys
          .filter((key) => key.startsWith('todo-static-') && key !== CACHE_NAME)
          .map((key) => caches.delete(key))
      ))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }

  // Never cache API responses, healthcheck, HTML documents, or the SW script itself
  const isStaticAsset = url.pathname.startsWith('/assets/') || url.pathname === '/manifest.json';
  if (!isStaticAsset) {
    return;
  }

  event.respondWith(
    caches.match(request).then((cached) => {
      if (cached) {
        return cached;
      }
      return fetch(request).then((response) => {
        if (response && response.ok && response.type === 'basic') {
          const copy = response.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
        }
        return response;
      });
    })
  );
});
JS;

        return new Response(200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Service-Worker-Allowed' => '/',
        ], $js . "\n");
    }
}
