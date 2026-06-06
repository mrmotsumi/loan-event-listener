<?php
// classes/EventDispatcher.php
//
// Minimal event dispatcher — replace with your framework's dispatcher
// or a library such as league/event in production.

class EventDispatcher {

    private static array $listeners = [];

    /**
     * Register a listener for an event.
     *
     * @param string   $event    Event name or '*' for wildcard
     * @param callable $callback Handler callable
     * @param int      $priority Higher = runs first (default 0)
     */
    public static function listen(string $event, callable $callback, int $priority = 0): void {
        self::$listeners[$event][] = ['callback' => $callback, 'priority' => $priority];
        usort(self::$listeners[$event], fn($a, $b) => $b['priority'] <=> $a['priority']);
    }

    /**
     * Fire an event and run all registered listeners.
     *
     * @param string $event   Event name  e.g. 'loan.issued'
     * @param array  $payload Data passed to each listener
     */
    public static function fire(string $event, array $payload = []): void {
        // Named listeners
        foreach (self::$listeners[$event] ?? [] as $listener) {
            call_user_func($listener['callback'], $payload);
        }
        // Wildcard listeners
        if ($event !== '*') {
            foreach (self::$listeners['*'] ?? [] as $listener) {
                call_user_func($listener['callback'], $payload);
            }
        }
    }
}
