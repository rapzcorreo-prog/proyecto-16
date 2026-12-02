<?php
declare(strict_types=1);

namespace App\Core\Http;

final class Router
{
    private array $routes = [];
    /** @var list<Middleware> */
    private array $middleware = [];

    public function addMiddleware(Middleware $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    public function get(string $path, callable $handler): void
    {
        $this->routes['GET'][$path] = $handler;
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes['POST'][$path] = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $handler = fn (Request $incoming): Response => $this->dispatchRoute($incoming);
        foreach (array_reverse($this->middleware) as $middleware) {
            $next = $handler;
            $handler = static fn (Request $incoming): Response => $middleware->handle($incoming, $next);
        }
        $response = $handler($request);
        if (!$response instanceof Response) {
            throw new \LogicException('El manejador de ruta debe devolver una respuesta.');
        }
        return $response;
    }

    private function dispatchRoute(Request $request): Response
    {
        if (isset($this->routes[$request->method][$request->path])) {
            $handler = $this->routes[$request->method][$request->path];
            $response = $handler($request);
            if (!$response instanceof Response) {
                throw new \LogicException('El manejador de ruta debe devolver una respuesta.');
            }
            return $response;
        }

        foreach ($this->routes as $routes) {
            if (isset($routes[$request->path])) {
                return new Response('Método no permitido.', 405, ['Content-Type' => 'text/plain; charset=UTF-8']);
            }
        }

        return new Response('Página no encontrada.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
