<?php

namespace FixtureApp\Support;

class DynamicDispatcher
{
    /**
     * The method name arrives as data, so a static analyzer cannot know
     * which method (if any) is invoked. This call is EXPECTED to stay
     * unresolved in the call graph.
     */
    public function dispatch(string $method): mixed
    {
        return $this->{$method}();
    }

    public function ping(): string
    {
        return 'pong';
    }

    public function status(): string
    {
        return 'ok';
    }
}
