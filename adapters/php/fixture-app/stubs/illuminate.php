<?php
// Minimal stand-ins for the Illuminate classes the fixture references.
// They exist so a static analyzer can resolve facade / model / request calls
// to concrete declarations, exactly as it would against real Laravel.
// They are NOT part of the application under analysis conceptually, but the
// analyzer cannot tell the difference; the fixture README records which
// resolutions are expected to land here.

namespace Illuminate\Database\Query {
    class Builder
    {
        public function insert(array $values): bool
        {
            return true;
        }

        public function get(): array
        {
            return [];
        }

        public function update(array $values): int
        {
            return 0;
        }

        public function where(string $column, mixed $value): static
        {
            return $this;
        }

        public function first(): mixed
        {
            return null;
        }
    }
}

namespace Illuminate\Database\Eloquent {
    use Illuminate\Database\Query\Builder;

    class Model
    {
        protected $table;

        public function save(): bool
        {
            return true;
        }

        public static function find(int|string $id): ?static
        {
            return null;
        }

        public static function query(): Builder
        {
            return new Builder();
        }

        public static function __callStatic(string $method, array $parameters): mixed
        {
            return null;
        }

        public function __call(string $method, array $parameters): mixed
        {
            return null;
        }
    }
}

namespace Illuminate\Http {
    class Request
    {
        public function input(string $key, mixed $default = null): mixed
        {
            return $default;
        }

        public function validate(array $rules): array
        {
            return [];
        }
    }

    class Response
    {
        public function status(): int
        {
            return 200;
        }

        public function json(): array
        {
            return [];
        }
    }
}

namespace Illuminate\Support\Facades {
    use Illuminate\Database\Query\Builder;
    use Illuminate\Http\Response;

    class DB
    {
        public static function table(string $table): Builder
        {
            return new Builder();
        }
    }

    class Cache
    {
        public static function get(string $key): mixed
        {
            return null;
        }

        public static function put(string $key, mixed $value, ?int $ttl = null): bool
        {
            return true;
        }

        public static function forget(string $key): bool
        {
            return true;
        }
    }

    class Http
    {
        public static function post(string $url, array $data = []): Response
        {
            return new Response();
        }

        public static function get(string $url): Response
        {
            return new Response();
        }
    }

    class Route
    {
        public static function get(string $uri, mixed $action): void
        {
        }

        public static function post(string $uri, mixed $action): void
        {
        }
    }
}
