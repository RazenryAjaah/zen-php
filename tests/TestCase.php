<?php

namespace Tests;

use App\Core\Auth;
use App\Core\Cache;
use App\Core\Config;
use App\Core\Container;
use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\ValidationException;
use App\Core\Gate;
use App\Core\Http;
use App\Core\Log;
use App\Core\PluginManager;
use App\Core\Request;
use App\Core\Response;
use App\Core\Route;
use App\Core\Scheduler;
use App\Core\TokenAuth;
use App\Core\ViewSection;
use Database\Database;
use Database\MigrationRunner;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected array $defaultHeaders = [];

    protected function setUp(): void
    {
        parent::setUp();

        putenv('APP_ENV=testing');
        putenv('APP_KEY=base64:WkhY9xN7vK2mQ4pR8sT1uV3wX5yZ6aB0cD2eF4gH6iJ=');
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=:memory:');
        putenv('CACHE_DRIVER=file');
        putenv('QUEUE_DRIVER=file');

        if (!function_exists('request')) {
            require_once dirname(__DIR__) . '/app/init.php';
        }

        $this->defaultHeaders = [];
        Cache::flush();
        Config::reset();
        Container::reset();
        PluginManager::reset();
        ViewSection::reset();
        Database::resetConnection();
        Database::flushQueryLog();
        Route::reset();
        Auth::reset();
        Gate::reset();
        Http::resetFakes();
        Log::reset();
        Scheduler::reset();
        Request::setInstance(null);
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['Authorization']);
    }

    /**
     * Run all pending migrations against the fresh in-memory SQLite database.
     */
    protected function refreshDatabase(): void
    {
        (new MigrationRunner())->run();
    }

    /**
     * Authenticate as a user for Web or API guard during feature tests.
     */
    protected function actingAs(mixed $user, string $guard = 'web'): static
    {
        Auth::guard($guard)->setUser($user);
        if ($guard === 'api') {
            $id = is_object($user) ? ($user->id ?? 1) : (is_array($user) ? ($user['id'] ?? 1) : 1);
            $token = TokenAuth::generateToken($id);
            $this->defaultHeaders['Authorization'] = "Bearer {$token}";
            $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";
        }
        return $this;
    }

    protected function withHeaders(array $headers): static
    {
        $this->defaultHeaders = array_merge($this->defaultHeaders, $headers);
        return $this;
    }

    protected function callHttp(string $method, string $uri, array $data = [], array $headers = [], bool $asJson = false): TestResponse
    {
        $allHeaders = array_merge($this->defaultHeaders, $headers);
        if ($asJson) {
            $allHeaders['Accept'] = 'application/json';
            $allHeaders['Content-Type'] = 'application/json';
        }

        $server = [
            'REQUEST_METHOD' => strtoupper($method),
            'REQUEST_URI'    => $uri,
            'REMOTE_ADDR'    => '127.0.0.1',
        ];
        foreach ($allHeaders as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }

        $query = [];
        $parsedQuery = parse_url($uri, PHP_URL_QUERY);
        if (is_string($parsedQuery) && $parsedQuery !== '') {
            parse_str($parsedQuery, $query);
        }

        $post = (!$asJson && in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) ? $data : [];
        $rawBody = $asJson && !empty($data) ? (string) json_encode($data) : '';

        $req = new Request($query, $post, [], $server, $_COOKIE ?? [], $rawBody);

        http_response_code(200);
        ob_start();
        try {
            $result = Route::resolve($req);
            $buffered = (string) ob_get_clean();
            $status = http_response_code() ?: 200;

            if ($result instanceof Response) {
                return new TestResponse($result->getStatusCode(), $result->getContent(), $result->getJson(), $result->getHeaders());
            }
            if (is_array($result)) {
                return new TestResponse($status, (string)json_encode($result), $result);
            }
            $body = is_string($result) && $result !== '' ? $result : $buffered;
            return new TestResponse($status, $body);
        } catch (ValidationException $e) {
            ob_end_clean();
            $res = Response::apiError($e->getMessage(), 422, 'VALIDATION_ERROR', $e->errors());
            return new TestResponse(422, $res->getContent(), $res->getJson(), $res->getHeaders());
        } catch (HttpException $e) {
            ob_end_clean();
            $res = Response::apiError($e->getMessage(), $e->getStatusCode(), $e->getErrorCode(), null, [], $e->getHeaders());
            return new TestResponse($e->getStatusCode(), $res->getContent(), $res->getJson(), $res->getHeaders());
        }
    }

    protected function get(string $uri, array $headers = []): TestResponse { return $this->callHttp('GET', $uri, [], $headers, false); }
    protected function post(string $uri, array $data = [], array $headers = []): TestResponse { return $this->callHttp('POST', $uri, $data, $headers, false); }
    protected function getJson(string $uri, array $headers = []): TestResponse { return $this->callHttp('GET', $uri, [], $headers, true); }
    protected function postJson(string $uri, array $data = [], array $headers = []): TestResponse { return $this->callHttp('POST', $uri, $data, $headers, true); }
    protected function putJson(string $uri, array $data = [], array $headers = []): TestResponse { return $this->callHttp('PUT', $uri, $data, $headers, true); }
    protected function patchJson(string $uri, array $data = [], array $headers = []): TestResponse { return $this->callHttp('PATCH', $uri, $data, $headers, true); }
    protected function deleteJson(string $uri, array $data = [], array $headers = []): TestResponse { return $this->callHttp('DELETE', $uri, $data, $headers, true); }

    protected function assertDatabaseHas(string $table, array $conditions): void
    {
        $db = (new Database())->table($table);
        foreach ($conditions as $col => $val) {
            $db->where($col, '=', $val);
        }
        $this->assertNotNull($db->first(), "Failed asserting that table [{$table}] contains matching row: " . json_encode($conditions));
    }

    protected function assertDatabaseMissing(string $table, array $conditions): void
    {
        $db = (new Database())->table($table);
        foreach ($conditions as $col => $val) {
            $db->where($col, '=', $val);
        }
        $this->assertNull($db->first(), "Failed asserting that table [{$table}] is missing row: " . json_encode($conditions));
    }
}
