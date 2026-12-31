<?php

namespace App\Controllers;

use App\Core\App;
use App\Core\Controller;

class ErrorController extends Controller
{
    public function notFound(): void
    {
        if (!headers_sent()) {
            http_response_code(404);
        }
        $data['title'] = '404 - Page Not Found';
        App::Layout('main', 'errors/404', $data);
    }

    public function serverError(?\Throwable $exception = null): void
    {
        if (!headers_sent()) {
            http_response_code(500);
        } else {
            if (env('APP_DEBUG', false) && $exception) {
                echo '<br><br><strong>Original Exception:</strong> '
                    . e($exception->getMessage()) . ' in '
                    . e($exception->getFile()) . ':' . (int)$exception->getLine() . '<br>';
            }
        }

        $data['title'] = '500 - Internal Server Error';
        $data['exception'] = $exception;

        try {
            App::Layout('main', 'errors/500', $data);
        } catch (\Throwable $e) {
            echo '<h1>500 Internal Server Error</h1>';
            if (env('APP_DEBUG', false) && $exception) {
                echo '<p>' . e($exception->getMessage()) . '</p>';
            }
        }
    }
}
