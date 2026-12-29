<?php
/** Tiny method+pattern router with middleware support. */
final class Router
{
    /** @var array<int, array{method:string,regex:string,named:array,handler:callable|array,middleware:array}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable|array $handler, array $middleware = []): void
    {
        $named = [];
        $regex = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$named) {
            $named[$m[1]] = true;
            return '([^/]+)';
        }, $pattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'named' => array_keys($named),
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function get(string $p, callable|array $h, array $m = []): void    { $this->add('GET', $p, $h, $m); }
    public function post(string $p, callable|array $h, array $m = []): void   { $this->add('POST', $p, $h, $m); }
    public function put(string $p, callable|array $h, array $m = []): void    { $this->add('PUT', $p, $h, $m); }
    public function patch(string $p, callable|array $h, array $m = []): void  { $this->add('PATCH', $p, $h, $m); }
    public function delete(string $p, callable|array $h, array $m = []): void { $this->add('DELETE', $p, $h, $m); }

    public function dispatch(Request $req): void
    {
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $req->path, $m)) continue;
            $pathMatched = true;
            if ($route['method'] !== $req->method) continue;

            foreach ($route['named'] as $i => $name) {
                $req->params[$name] = rawurldecode($m[$i + 1]);
            }
            foreach ($route['middleware'] as $mw) {
                Middleware::run($mw, $req);
            }
            $handler = $route['handler'];
            if (is_array($handler)) {
                [$class, $method] = $handler;
                $obj = new $class();
                $obj->$method($req);
            } else {
                $handler($req);
            }
            return;
        }
        if ($pathMatched) {
            Response::error('METHOD_NOT_ALLOWED', 'Method not allowed.', 405);
        }
        Response::error('NOT_FOUND', 'Endpoint not found.', 404);
    }
}
