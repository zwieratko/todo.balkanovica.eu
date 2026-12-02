<?php

declare(strict_types=1);

namespace App;

final class AuthController
{
    private AuthService $auth;

    public function __construct(AuthService $auth)
    {
        $this->auth = $auth;
    }

    public function login(Request $request): Response
    {
        Csrf::verifyOrigin($request);

        if (!$request->isJsonContentType()) {
            throw new HttpException(415, 'invalid_content_type', I18n::t('error.invalid_content_type'));
        }

        $body = $request->jsonBody();
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;

        if (!is_string($username) || !is_string($password) || trim($username) === '' || $password === '') {
            throw new HttpException(400, 'validation_error', I18n::t('error.validation'));
        }

        $result = $this->auth->attemptLogin(
            $username,
            $password,
            $request->remoteAddr(),
            $request->userAgent()
        );

        if ($result['rate_limited']) {
            return Response::error('rate_limited', I18n::t('error.rate_limited'), 429)
                ->withHeader('Retry-After', (string) $result['retry_after']);
        }

        $session = $result['session'];
        if (!$session instanceof AuthenticatedSession) {
            return Response::error('invalid_credentials', I18n::t('error.invalid_credentials'), 401);
        }

        $version = AppVersion::current();

        return Response::json([
            'user' => [
                'id' => $session->userId,
                'username' => $session->username,
            ],
            'csrf_token' => $session->csrfToken,
            'app_version' => $version,
        ], 200)
            ->withHeader('X-App-Version', $version)
            ->withCookie($this->auth->formatSessionCookie($session->rawToken));
    }

    public function me(Request $request): Response
    {
        $session = $this->auth->requireAuthenticated($request);
        $version = AppVersion::current();

        $response = Response::json([
            'user' => [
                'id' => $session->userId,
                'username' => $session->username,
            ],
            'csrf_token' => $session->csrfToken,
            'app_version' => $version,
        ], 200);

        return $this->auth->attachRefreshedCookie($response, $session);
    }

    public function logout(Request $request): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        $this->auth->logout($session);

        return Response::json(['status' => 'ok'], 200)
            ->withCookie($this->auth->formatClearCookie());
    }

    public function logoutAll(Request $request): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        $this->auth->logoutAll($session);

        return Response::json(['status' => 'ok'], 200)
            ->withCookie($this->auth->formatClearCookie());
    }
}
