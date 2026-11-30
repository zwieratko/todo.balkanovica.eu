<?php

declare(strict_types=1);

namespace App;

final class ListController
{
    private AuthService $auth;
    private ListRepository $lists;
    private Config $config;

    public function __construct(AuthService $auth, ListRepository $lists, Config $config)
    {
        $this->auth = $auth;
        $this->lists = $lists;
        $this->config = $config;
    }

    public function index(Request $request): Response
    {
        $session = $this->auth->requireAuthenticated($request);
        $items = $this->lists->findAllForUser($session->userId);

        return $this->auth->attachRefreshedCookie(
            Response::json(['lists' => $items], 200),
            $session
        );
    }

    public function create(Request $request): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        InputValidator::requireJson($request);

        $body = $request->jsonBody();
        $name = InputValidator::requiredSingleLineText(
            $body['name'] ?? null,
            $this->config->maxListNameLength(),
            'invalid_list_name',
            'error.invalid_list_name'
        );

        $created = $this->lists->create($session->userId, $name, $this->config->maxListsPerUser());

        return $this->auth->attachRefreshedCookie(
            Response::json(['list' => $created], 201),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        InputValidator::requireJson($request);

        $listId = InputValidator::positiveIntId($params['id'] ?? null);
        $body = $request->jsonBody();

        $changes = [];
        if (array_key_exists('name', $body)) {
            $changes['name'] = InputValidator::requiredSingleLineText(
                $body['name'],
                $this->config->maxListNameLength(),
                'invalid_list_name',
                'error.invalid_list_name'
            );
        }

        $changes = array_merge($changes, InputValidator::parseReorderFields($body));

        if ($changes === []) {
            throw new HttpException(400, 'validation_error', I18n::t('error.validation'));
        }

        $updated = $this->lists->update($session->userId, $listId, $changes);
        if ($updated === null) {
            throw new HttpException(404, 'list_not_found', I18n::t('error.list_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['list' => $updated], 200),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        $listId = InputValidator::positiveIntId($params['id'] ?? null);

        $deleted = $this->lists->softDelete($session->userId, $listId);
        if (!$deleted) {
            throw new HttpException(404, 'list_not_found', I18n::t('error.list_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['status' => 'ok', 'id' => $listId], 200),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function restore(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        $listId = InputValidator::positiveIntId($params['id'] ?? null);

        $restored = $this->lists->restore($session->userId, $listId, $this->config->maxListsPerUser());
        if ($restored === null) {
            throw new HttpException(404, 'list_not_found', I18n::t('error.list_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['list' => $restored], 200),
            $session
        );
    }
}
