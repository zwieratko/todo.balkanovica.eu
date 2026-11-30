<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\HttpException;
use App\Request;
use App\Response;
use App\Router;
use Tests\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesExactAndParameterizedRoutes(): void
    {
        $router = new Router();
        $router->add('GET', '/healthz', static fn (): Response => Response::json(['status' => 'ok']));
        $router->add('GET', '/api/lists/{id}/tasks', static fn (Request $req, array $params): Response => Response::json([
            'list_id' => $params['id'],
        ]));

        $res1 = $router->dispatch(new Request('GET', '/healthz'));
        $this->assertSame(200, $res1->status());
        $this->assertSame('{"status":"ok"}', $res1->body());

        $res2 = $router->dispatch(new Request('GET', '/api/lists/42/tasks/'));
        $this->assertSame(200, $res2->status());
        $this->assertSame('{"list_id":"42"}', $res2->body());
    }

    public function testHeadMatchesGetRoute(): void
    {
        $router = new Router();
        $router->add('GET', '/healthz', static fn (): Response => Response::json(['status' => 'ok']));

        $res = $router->dispatch(new Request('HEAD', '/healthz'));
        $this->assertSame(200, $res->status());
    }

    public function testReturns404WithUnifiedErrorFormat(): void
    {
        $router = new Router();
        $res = $router->dispatch(new Request('GET', '/api/unknown'));

        $this->assertSame(404, $res->status());
        $payload = json_decode($res->body(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame('not_found', $payload['error']['code']);
        $this->assertTrue(is_string($payload['error']['message']) && $payload['error']['message'] !== '');
    }

    public function testReturns405WithAllowHeader(): void
    {
        $router = new Router();
        $router->add('GET', '/healthz', static fn (): Response => Response::json(['status' => 'ok']));

        $res = $router->dispatch(new Request('POST', '/healthz'));
        $this->assertSame(405, $res->status());
        $this->assertSame('GET, HEAD', $res->header('Allow'));
    }

    public function testConvertsHttpExceptionToErrorResponse(): void
    {
        $router = new Router();
        $router->add('POST', '/api/items', static function (Request $req): Response {
            $req->jsonBody();
            return Response::json(['ok' => true]);
        });

        $resInvalid = $router->dispatch(new Request('POST', '/api/items', [], [], '{bad json'));
        $this->assertSame(400, $resInvalid->status());
        $this->assertContains('"invalid_json"', $resInvalid->body());

        $resTooLarge = $router->dispatch(new Request('POST', '/api/items', [], [], '', true));
        $this->assertSame(413, $resTooLarge->status());
        $this->assertContains('"payload_too_large"', $resTooLarge->body());

        $router->add('GET', '/api/fail', static function (): Response {
            throw new HttpException(422, 'validation_error', 'Neplatný vstup.');
        });
        $resCustom = $router->dispatch(new Request('GET', '/api/fail'));
        $this->assertSame(422, $resCustom->status());
        $this->assertContains('"validation_error"', $resCustom->body());
    }
}
