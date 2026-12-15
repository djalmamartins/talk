<?php
declare(strict_types=1);

namespace ConnectTalk\Http;

/**
 * Roteador mínimo: método + padrão → função. Sem framework, de propósito.
 *
 *   {nome}        número (vira int), que é o que o Talk usa em quase toda URL
 *   {nome:regex}  texto que casa com a regex (fica string), ex.: {code:[a-f0-9]{64}}
 *
 *   $r->get('/api/conversations/{id}/panel', fn (array $p) => ...);
 *   $r->before('/api/jack/', fn (string $path) => ...); // roda antes de qualquer rota com esse começo
 *   $r->dispatch('GET', '/api/conversations/7/panel');  // true se achou a rota
 *   $r->allowed('/api/conversations/7/accept');          // ['POST']: o caminho existe, o método não
 */
final class Router
{
    /** @var list<array{string,string,callable,list<string>}> */
    private array $routes = [];

    /** @var list<array{string,callable}> */
    private array $before = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable $handler): void
    {
        $numeric = [];
        $regex = '';
        $pos = 0;
        preg_match_all('/\{(\w+)(?::((?:[^{}]|\{\d+(?:,\d*)?\})+))?\}/', $pattern, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($all as $m) {
            $regex .= preg_quote(substr($pattern, $pos, $m[0][1] - $pos), '#');
            $name = $m[1][0];
            if (isset($m[2]) && $m[2][1] >= 0) {
                $regex .= '(?<' . $name . '>' . $m[2][0] . ')';
            } else {
                $regex .= '(?<' . $name . '>\d+)';
                $numeric[] = $name;
            }
            $pos = $m[0][1] + strlen($m[0][0]);
        }
        $regex .= preg_quote(substr($pattern, $pos), '#');
        $this->routes[] = [$method, '#^' . $regex . '$#', $handler, $numeric];
    }

    /** Função que roda antes das rotas para todo caminho com este começo (qualquer método), ex.: uma conferência de acesso. */
    public function before(string $prefix, callable $fn): void
    {
        $this->before[] = [$prefix, $fn];
    }

    /** Métodos que têm rota para este caminho (para responder 405 em vez de 404 quando só o método está errado). */
    public function allowed(string $path): array
    {
        $out = [];
        foreach ($this->routes as [$m, $regex]) {
            if (preg_match($regex, $path)) {
                $out[$m] = true;
            }
        }
        return array_keys($out);
    }

    /** Executa a primeira rota que bate. Retorna false quando nenhuma bate (o chamador decide o 404). */
    public function dispatch(string $method, string $path): bool
    {
        foreach ($this->before as [$prefix, $fn]) {
            if (str_starts_with($path, $prefix)) {
                $fn($path);
            }
        }
        foreach ($this->routes as [$m, $regex, $handler, $numeric]) {
            if ($m === $method && preg_match($regex, $path, $match)) {
                $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
                foreach ($numeric as $name) {
                    $params[$name] = (int) $params[$name];
                }
                $handler($params);
                return true;
            }
        }
        return false;
    }
}
