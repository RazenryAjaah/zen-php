<?php

namespace App\Controllers;

use App\Core\App;
use App\Core\Controller;
use App\Core\Response;

class HomeController extends Controller
{
    public function index(): mixed
    {
        if (App::frontendMode() === 'api') {
            return Response::apiSuccess([
                'framework' => 'Zen PHP Framework',
                'version'   => '11.0.0',
                'mode'      => 'api',
                'docs'      => [
                    'swagger' => baseUrl('/docs'),
                    'scalar'  => baseUrl('/docs/scalar'),
                    'openapi' => baseUrl('/docs/openapi.json'),
                    'postman' => baseUrl('/docs/postman.json'),
                ],
                'health'    => baseUrl('/health'),
            ], 'Zen PHP API Backend is running');
        }

        if (App::frontendMode() === 'inertia') {
            App::React('Dashboard', [
                'title' => 'Zen PHP Framework',
                'mode'  => App::frontendMode(),
            ]);
            return null;
        }

        App::Layout('main', 'home/index', [
            'title' => 'Zen PHP Framework',
            'mode'  => App::frontendMode(),
        ]);
        return null;
    }
}
