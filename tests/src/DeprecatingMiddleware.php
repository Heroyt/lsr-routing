<?php

declare(strict_types=1);

namespace Lsr\Core\Routing\Tests\Mockup;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serializes and unserializes fine, but uses a "deprecated" API while doing so, like a dependency that has not caught
 * up with a new PHP version yet.
 */
final class DeprecatingMiddleware implements MiddlewareInterface
{
    public function __construct(
        public string $name = 'deprecating',
    ) {
    }

    /**
     * @return array{name: string}
     */
    public function __serialize(): array {
        trigger_error('DeprecatingMiddleware::__serialize() uses a deprecated API.', E_USER_DEPRECATED);
        return ['name' => $this->name];
    }

    /**
     * @param array{name: string} $data
     */
    public function __unserialize(array $data): void {
        trigger_error('DeprecatingMiddleware::__unserialize() uses a deprecated API.', E_USER_DEPRECATED);
        $this->name = $data['name'];
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
        return $handler->handle($request);
    }
}
