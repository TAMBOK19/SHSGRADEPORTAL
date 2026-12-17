<?php
declare(strict_types=1);

final class Router
{
    /** @var array<int, array{method:string,regex:string,params:array,handler:callable,middlewares:array}> */
    private array $routes = [];
    private string $prefix = '';
    private array $groupMiddlewares = [];

    public function get(string $path, callable $handler, array $middlewares = []): void { $this->add('GET', $path, $handler, $middlewares); }
    public function post(string $path, callable $handler, array $middlewares = []): void { $this->add('POST', $path, $handler, $middlewares); }
    public function put(string $path, callable $handler, array $middlewares = []): void { $this->add('PUT', $path, $handler, $middlewares); }
    public function patch(string $path, callable $handler, array $middlewares = []): void { $this->add('PATCH', $path, $handler, $middlewares); }
    public function delete(string $path, callable $handler, array $middlewares = []): void { $this->add('DELETE', $path, $handler, $middlewares); }

    public function add(string $method, string $path, callable $handler, array $middlewares = []): void
    {
        $full = $this->prefix . $path;
        if ($full !== '/' && substr($full, -1) === '/') {
            $full = rtrim($full, '/');
        }
        $params = [];
        $regex = preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', function ($m) use (&$params) {
            $params[] = $m[1];
            return '([^/]+)';
        }, $full);
        $regex = '#^' . $regex . '$#i';
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => $regex,
            'params' => $params,
            'handler' => $handler,
            'middlewares' => array_merge($this->groupMiddlewares, $middlewares),
        ];
    }

    /**
     * Register routes under a shared prefix with group-level middleware.
     * The callback receives this router; paths passed inside are relative to prefix.
     */
    public function group(string $prefix, array $middlewares, callable $register): void
    {
        $prevPrefix = $this->prefix;
        $prevMiddlewares = $this->groupMiddlewares;
        $this->prefix = $prevPrefix . $prefix;
        $this->groupMiddlewares = array_merge($prevMiddlewares, $middlewares);
        try {
            $register($this);
        } finally {
            $this->prefix = $prevPrefix;
            $this->groupMiddlewares = $prevMiddlewares;
        }
    }

    public function dispatch(Request $req): void
    {
        $method = $req->method;
        $isHead = $method === 'HEAD';
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method && !($isHead && $route['method'] === 'GET')) {
                continue;
            }
            if (!preg_match($route['regex'], $req->path, $m)) {
                continue;
            }
            $params = [];
            foreach ($route['params'] as $i => $name) {
                $params[$name] = $m[$i + 1] ?? '';
            }
            $req->params = $params;
            foreach ($route['middlewares'] as $mw) {
                if (call_user_func($mw, $req) === false) {
                    return;
                }
            }
            call_user_func($route['handler'], $req);
            return;
        }
        Response::json(['error' => 'API endpoint not found.'], 404);
    }
}
