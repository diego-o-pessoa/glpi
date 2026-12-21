<?php

declare(strict_types=1);

namespace GlpiPlugin\Janetia;

/**
 * Servidor MCP (Model Context Protocol) por stdio: JSON-RPC 2.0, uma mensagem
 * por linha. A CLI do Claude abre este processo e chama as ferramentas da Janet.
 * So o protocolo: as ferramentas vem de fora (nome => [descricao, schema, funcao]).
 */
final class McpServer
{
    /** @var array<string, array{0:string, 1:array<string, mixed>, 2:callable}> */
    private array $tools;

    /** @var callable|null registra cada chamada (nome, argumentos, ok, segundos) */
    private $logger;

    /** @param array<string, array{0:string, 1:array<string, mixed>, 2:callable}> $tools */
    public function __construct(array $tools, ?callable $logger = null)
    {
        $this->tools = $tools;
        $this->logger = $logger;
    }

    /** Le do stdin ate fechar. */
    public function serve($in = STDIN, $out = STDOUT): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $reply = $this->handle($line);
            if ($reply !== null) {
                fwrite($out, $reply . "\n");
                fflush($out);
            }
        }
    }

    /** Uma mensagem JSON-RPC; devolve a resposta (ou null para notificacao). */
    public function handle(string $line): ?string
    {
        $msg = json_decode($line, true);
        if (!is_array($msg)) {
            return $this->error(null, -32700, 'JSON inválido');
        }
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if (!array_key_exists('id', $msg)) {
            // Notificacoes (initialized, cancelled): nada a responder
            return null;
        }
        switch ($method) {
            case 'initialize':
                return $this->result($id, [
                    'protocolVersion' => (string) ($params['protocolVersion'] ?? '2025-06-18'),
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => ['name' => 'janet', 'version' => '1.0.0'],
                ]);
            case 'ping':
                return $this->result($id, new \stdClass());
            case 'tools/list':
                $list = [];
                foreach ($this->tools as $name => [$desc, $schema]) {
                    $list[] = ['name' => $name, 'description' => $desc, 'inputSchema' => $schema];
                }
                return $this->result($id, ['tools' => $list]);
            case 'tools/call':
                return $this->result($id, $this->call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []));
            case 'resources/list':
                return $this->result($id, ['resources' => []]);
            case 'prompts/list':
                return $this->result($id, ['prompts' => []]);
            default:
                return $this->error($id, -32601, 'Método não suportado: ' . $method);
        }
    }

    /** @return array<string, mixed> */
    private function call(string $name, array $args): array
    {
        if (!isset($this->tools[$name])) {
            return ['content' => [['type' => 'text', 'text' => 'Ferramenta desconhecida: ' . $name]], 'isError' => true];
        }
        $start = microtime(true);
        $ok = true;
        try {
            $res = ($this->tools[$name][2])($args);
            $text = is_string($res) ? $res : (string) json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            $ok = false;
            $text = 'Erro: ' . $e->getMessage();
        }
        if ($this->logger !== null) {
            try {
                ($this->logger)($name, $args, $ok, round(microtime(true) - $start, 2));
            } catch (\Throwable) {
            }
        }
        // Resposta grande demais atrapalha o modelo: corta com aviso
        if (mb_strlen($text) > 60000) {
            $text = mb_substr($text, 0, 60000) . "\n[resultado cortado: refine os filtros]";
        }
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok];
    }

    private function result(mixed $id, mixed $result): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function error(mixed $id, int $code, string $message): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_UNICODE);
    }
}
