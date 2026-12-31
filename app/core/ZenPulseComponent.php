<?php

namespace App\Core;

use App\Core\Attributes\On;

/**
 * Zen Pulse Reactive Component (React + Livewire-3 Ergonomics)
 *
 * Supports:
 *  - Props via `mount($params)` or `<zen:Card :title="$title" />`
 *  - Children/Slot via `$this->slot` (`<zen:Card>Inner HTML</zen:Card>`)
 *  - Cross-component communication: `$this->dispatch('event', $data)` / `$this->dispatchTo('Target', 'event', $data)`
 *  - Event listeners via `protected array $listeners = ['event' => 'method']` OR `#[On('event')]` attribute
 *  - Reactive property watchers: `updated<Property>($value)` / `updated($prop, $value)`
 *  - HMAC-SHA256 signed state & reflection caching
 */
abstract class ZenPulseComponent
{
    public ?string $id = null;

    /** Inner HTML children passed between `<zen:Comp>...</zen:Comp>` (like React `props.children`) */
    public string $slot = '';

    /** @var array<string, string> Event name => handler method name */
    protected array $listeners = [];

    /** @var array<int, array{name: string, target: ?string, payload: array}> Outgoing events queued during this request */
    protected array $dispatchedEvents = [];

    private const FORBIDDEN_ACTIONS = [
        '__construct', '__destruct', '__call', '__callStatic', '__get', '__set',
        'mount', 'hydrate', 'getState', 'render', 'renderComponent',
        'signState', 'verifyStateSignature', 'isAllowedAction', 'isPublicWritableProperty',
        'dispatch', 'dispatchTo', 'emit', 'getDispatchedEvents', 'clearDispatchedEvents',
        'getListeners', 'getListenerMethod', 'notifyPropertyUpdated',
    ];

    private static array $metaCache = [];

    public function mount(array $params = []): void
    {
        foreach ($params as $key => $value) {
            if ($this->isPublicWritableProperty((string)$key)) {
                $this->{$key} = $value;
            }
        }
    }

    abstract public function render(): string;

    /**
     * Broadcast an event with data payload to ALL listening Zen Pulse components on the page (and browser JS).
     */
    public function dispatch(string $event, mixed ...$payload): void
    {
        $this->dispatchedEvents[] = [
            'name'    => $event,
            'target'  => null,
            'payload' => array_values($payload),
        ];
    }

    /**
     * Send an event with data payload specifically to one target component (e.g. `CartBadge`).
     */
    public function dispatchTo(string $targetComponent, string $event, mixed ...$payload): void
    {
        $this->dispatchedEvents[] = [
            'name'    => $event,
            'target'  => ucfirst($targetComponent),
            'payload' => array_values($payload),
        ];
    }

    /**
     * Friendly alias for dispatch().
     */
    public function emit(string $event, mixed ...$payload): void
    {
        $this->dispatch($event, ...$payload);
    }

    public function getDispatchedEvents(): array
    {
        return $this->dispatchedEvents;
    }

    public function clearDispatchedEvents(): void
    {
        $this->dispatchedEvents = [];
    }

    /**
     * Trigger reactive watcher hooks when a `zen-model` property updates (like React useEffect / Livewire updated*).
     */
    public function notifyPropertyUpdated(string $property, mixed $value): void
    {
        $specific = 'updated' . Str::studly($property);
        if (method_exists($this, $specific)) {
            $this->{$specific}($value);
        }
        if (method_exists($this, 'updated')) {
            $this->updated($property, $value);
        }
    }

    protected static function classMeta(string $class): array
    {
        if (isset(self::$metaCache[$class])) {
            return self::$metaCache[$class];
        }

        $reflect = new \ReflectionClass($class);
        $props = [];
        foreach ($reflect->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            $name = $prop->getName();
            if ($prop->isStatic() || $prop->isReadOnly() || $name === 'id' || str_starts_with($name, '_')) {
                continue;
            }
            $props[$name] = true;
        }

        $actions = [];
        $attrListeners = [];
        foreach ($reflect->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if ($method->isStatic() || str_starts_with($name, '__') || in_array($name, self::FORBIDDEN_ACTIONS, true)) {
                continue;
            }
            if ($method->getDeclaringClass()->getName() === self::class) {
                continue;
            }
            $actions[$name] = true;

            foreach ($method->getAttributes(On::class) as $attr) {
                /** @var On $on */
                $on = $attr->newInstance();
                $attrListeners[$on->event] = $name;
            }
        }

        return self::$metaCache[$class] = [
            'props'         => $props,
            'actions'       => $actions,
            'attrListeners' => $attrListeners,
        ];
    }

    /**
     * Return merged event => method listener map (both `$listeners` property and `#[On(...)]` attributes).
     */
    public function getListeners(): array
    {
        $meta = self::classMeta(static::class);
        return array_merge($this->listeners, $meta['attrListeners']);
    }

    public function getListenerMethod(string $eventName): ?string
    {
        $listeners = $this->getListeners();
        $method = $listeners[$eventName] ?? null;
        if (is_string($method) && $this->isAllowedAction($method)) {
            return $method;
        }
        return null;
    }

    public function isPublicWritableProperty(string $property): bool
    {
        $meta = self::classMeta(static::class);
        return isset($meta['props'][$property]);
    }

    public function isAllowedAction(string $action): bool
    {
        $meta = self::classMeta(static::class);
        return isset($meta['actions'][$action]);
    }

    public function getState(): array
    {
        $meta = self::classMeta(static::class);
        $state = [];
        foreach (array_keys($meta['props']) as $name) {
            if ($name === 'slot' && $this->slot === '') {
                continue;
            }
            $state[$name] = $this->{$name};
        }
        ksort($state);
        return $state;
    }

    public function hydrate(array $state): void
    {
        foreach ($state as $key => $value) {
            if ($this->isPublicWritableProperty((string)$key)) {
                $this->{$key} = $value;
            }
        }
    }

    public static function signState(string $componentName, string $id, array $state): string
    {
        ksort($state);
        $canonical = json_encode([
            'component' => $componentName,
            'id'        => $id,
            'state'     => $state,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return Crypt::sign((string)$canonical, 'zen-pulse-state');
    }

    public static function verifyStateSignature(string $componentName, string $id, array $state, string $checksum): bool
    {
        if ($checksum === '') {
            return false;
        }
        ksort($state);
        $canonical = json_encode([
            'component' => $componentName,
            'id'        => $id,
            'state'     => $state,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return Crypt::verifySignature((string)$canonical, $checksum, 'zen-pulse-state');
    }

    /**
     * Render a Zen Pulse component with props, optional inner children (`$slot`), signed state & listeners.
     */
    public static function renderComponent(string $name, array $params = [], string $slot = ''): string
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Invalid Zen Pulse component name [{$name}].");
        }

        $componentName = ucfirst($name);
        $class = "App\\Pulse\\{$componentName}";
        if (!class_exists($class) || !is_subclass_of($class, self::class)) {
            throw new \RuntimeException("Zen Pulse component [{$componentName}] not found.");
        }

        /** @var ZenPulseComponent $component */
        $component = Container::getInstance()->make($class);
        $component->id = 'zen-pulse-' . bin2hex(random_bytes(6));
        if ($slot !== '') {
            $component->slot = $slot;
        }
        $component->mount($params);

        $state = $component->getState();
        $checksum = self::signState($componentName, $component->id, $state);
        $stateJson = htmlspecialchars((string)json_encode($state, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        $listeners = array_keys($component->getListeners());
        $listenersAttr = !empty($listeners)
            ? ' zen-listeners="' . htmlspecialchars((string)json_encode($listeners), ENT_QUOTES, 'UTF-8') . '"'
            : '';

        $html = $component->render();

        return sprintf(
            '<div zen-id="%s" zen-component="%s" zen-state="%s" zen-checksum="%s"%s>%s</div>',
            htmlspecialchars($component->id, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($componentName, ENT_QUOTES, 'UTF-8'),
            $stateJson,
            htmlspecialchars($checksum, ENT_QUOTES, 'UTF-8'),
            $listenersAttr,
            $html
        );
    }
}
