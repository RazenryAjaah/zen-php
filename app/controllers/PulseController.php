<?php

namespace App\Controllers;

use App\Core\Config;
use App\Core\Container;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\ZenPulseComponent;

class PulseController extends Controller
{
    public function handle(?Request $request = null): string
    {
        $request = $request ?? Request::capture();

        // 1. CSRF Protection (when enabled in config/frontend.php)
        if (Config::get('frontend.pulse.csrf', true) && !Response::isTesting()) {
            if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
                session_start();
            }
            $sessionToken = $_SESSION['_csrf_token'] ?? '';
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $providedToken = $request->header('X-CSRF-TOKEN') ?? $request->json('_token');
            if ($sessionToken !== '' && (!is_string($providedToken) || !hash_equals($sessionToken, $providedToken))) {
                return Response::make()->json(['error' => 'CSRF token mismatch'], 419);
            }
        } elseif (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $input = $request->json();
        if (empty($input) || empty($input['component']) || !is_string($input['component'])) {
            return Response::make()->json(['error' => 'Invalid Zen Pulse payload'], 400);
        }

        // 2. Strict component name & subclass validation
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $input['component'])) {
            return Response::make()->json(['error' => 'Invalid component name'], 400);
        }

        $componentName = ucfirst($input['component']);
        $class = "App\\Pulse\\{$componentName}";

        if (!class_exists($class) || !is_subclass_of($class, ZenPulseComponent::class)) {
            return Response::make()->json(['error' => "Zen Pulse Component [{$componentName}] not found"], 404);
        }

        $id = is_string($input['id'] ?? null) && $input['id'] !== '' ? $input['id'] : ('zen-pulse-' . bin2hex(random_bytes(6)));
        $state = is_array($input['state'] ?? null) ? $input['state'] : [];
        $checksum = is_string($input['checksum'] ?? null) ? $input['checksum'] : '';

        // 3. Verify HMAC state integrity to prevent client-side state tampering!
        if (Config::get('frontend.pulse.sign_state', true)) {
            if (!ZenPulseComponent::verifyStateSignature($componentName, $id, $state, $checksum)) {
                return Response::make()->json([
                    'error' => 'Zen Pulse state checksum mismatch. State tampering detected or expired.',
                ], 403);
            }
        }

        $container = Container::getInstance();

        /** @var ZenPulseComponent $component */
        $component = $container->make($class);
        $component->id = $id;
        $component->hydrate($state);

        // 4A. Deliver cross-component event (`event` + `payload`) to registered listener (`#[On]` or `$listeners`)
        if (!empty($input['event']) && is_string($input['event'])) {
            $eventName = $input['event'];
            $payload = is_array($input['payload'] ?? null) ? array_values($input['payload']) : [];
            $listenerMethod = $component->getListenerMethod($eventName);
            if ($listenerMethod === null) {
                return Response::make()->json(['error' => "Event [{$eventName}] has no listener on [{$componentName}]"], 403);
            }
            $container->call([$component, $listenerMethod], $payload);
        }

        // 4B. Execute allowlisted public component action (supports Container method DI!)
        if (!empty($input['action']) && is_string($input['action'])) {
            $action = $input['action'];
            $args = is_array($input['args'] ?? null) ? array_values($input['args']) : [];
            if (!$component->isAllowedAction($action)) {
                return Response::make()->json(['error' => "Action [{$action}] is not allowed on [{$componentName}]"], 403);
            }
            $container->call([$component, $action], $args);
        }

        // 5. Handle safe public property update (zen-model) + trigger updated<Prop>() watcher hooks!
        if (!empty($input['property']) && is_string($input['property'])) {
            $prop = $input['property'];
            $value = $input['value'] ?? null;
            if (!$component->isPublicWritableProperty($prop)) {
                return Response::make()->json(['error' => "Property [{$prop}] is not writable"], 403);
            }
            $component->{$prop} = $value;
            $component->notifyPropertyUpdated($prop, $value);
        }

        $html = $component->render();
        $newState = $component->getState();
        $newChecksum = ZenPulseComponent::signState($componentName, $component->id, $newState);
        $events = $component->getDispatchedEvents();

        $responsePayload = [
            'id'       => $component->id,
            'html'     => $html,
            'state'    => $newState,
            'checksum' => $newChecksum,
        ];
        if (!empty($events)) {
            $responsePayload['events'] = $events;
        }

        return Response::make()->json($responsePayload, 200);
    }
}
