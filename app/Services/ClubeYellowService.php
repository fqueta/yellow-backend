<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Integração com o Clube Yellow Antena+.
 *
 * Responsável por:
 *  - gerar o link de entrada assinado (HMAC-SHA256);
 *  - sincronizar vidas na API de Vidas;
 *  - bloquear, desbloquear e cancelar vidas.
 */
class ClubeYellowService
{
    protected string $urlClube;
    protected string $segredoLink;
    protected string $urlVidas;
    protected string $ambiente;
    protected string $token;
    protected int $timeout = 10;

    public function __construct()
    {
        $this->urlClube = rtrim((string) (Qlib::qoption('clube_yellow_url') ?: 'https://antenamais.clubeyellow.com.br'), '/');
        $this->segredoLink = (string) (Qlib::qoption('clube_yellow_link_secret') ?: '');
        $this->urlVidas = rtrim((string) (Qlib::qoption('clube_yellow_vidas_url') ?: 'https://aevnipbuvcocdeevbcpx.supabase.co/functions/v1/api-vidas'), '/');
        $this->ambiente = (string) (Qlib::qoption('clube_yellow_vidas_ambiente') ?: 'producao');

        $tokenTeste = (string) (Qlib::qoption('clube_yellow_vidas_token_teste') ?: '');
        $tokenProducao = (string) (Qlib::qoption('clube_yellow_vidas_token_producao') ?: '');
        $this->token = $this->ambiente === 'teste' ? $tokenTeste : $tokenProducao;
    }

    /**
     * Codifica em base64url (troca + por -, / por _ e remove o = final).
     */
    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Assinatura HMAC-SHA256 calculada sobre a carga já codificada.
     */
    public static function assinarCarga(string $carga, string $segredo): string
    {
        return self::base64UrlEncode(hash_hmac('sha256', $carga, $segredo, true));
    }

    /**
     * Monta os dados de uma vida a partir do cliente local.
     *
     * @param mixed $client
     */
    public static function dadosDoCliente($client, bool $completo = true): array
    {
        $dados = [
            'cpf' => preg_replace('/\D/', '', (string) ($client->cpf ?? '')),
        ];

        if ($completo) {
            $dados['nome_completo'] = $client->name ?? null;
            $dados['email'] = $client->email ?? null;
            $dados['telefone'] = self::telefoneDoCliente($client);
        }

        return array_filter($dados, function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * Só envia nome/e-mail/telefone quando o cliente já concluiu o cadastro.
     *
     * @param mixed $client
     */
    public static function deveEnviarCompleto($client): bool
    {
        $status = $client->status ?? null;
        $name = (string) ($client->name ?? '');

        return $status === 'actived' && !str_starts_with($name, 'Pre cadastro');
    }

    /**
     * Extrai o telefone do cliente (config.celular e variações), somente dígitos.
     *
     * @param mixed $client
     */
    public static function telefoneDoCliente($client): ?string
    {
        $config = $client->config ?? [];
        if (is_string($config)) {
            $config = json_decode($config, true) ?: [];
        }
        if (!is_array($config)) {
            $config = [];
        }

        $telefone = $config['celular'] ?? $config['phone'] ?? $config['telefone'] ?? null;
        $digitos = $telefone ? preg_replace('/\D/', '', (string) $telefone) : '';

        return $digitos !== '' ? $digitos : null;
    }

    /**
     * Gera o link de entrada assinado do clube.
     *
     * @return array{exec: bool, link?: string, message?: string, carga?: string, assinatura?: string}
     */
    public function gerarLinkEntrada(string $cpf, ?string $nome = null, ?string $destino = null, ?int $exp = null): array
    {
        $cpf = preg_replace('/\D/', '', $cpf);

        if (strlen($cpf) !== 11) {
            return ['exec' => false, 'message' => 'CPF inválido para gerar o link do clube'];
        }

        if ($this->segredoLink === '') {
            Log::error('Clube Yellow: segredo do link não configurado (clube_yellow_link_secret).');
            return ['exec' => false, 'message' => 'Segredo do link do clube não configurado'];
        }

        $payload = [
            'cpf' => $cpf,
            'exp' => $exp ?? (time() + 300),
        ];
        if ($nome) {
            $payload['nome'] = $nome;
        }
        if ($destino) {
            $payload['destino'] = $destino;
        }

        $carga = self::base64UrlEncode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $assinatura = self::assinarCarga($carga, $this->segredoLink);

        return [
            'exec' => true,
            'link' => $this->urlClube . '/e?d=' . $carga . '&s=' . $assinatura,
            'carga' => $carga,
            'assinatura' => $assinatura,
        ];
    }

    /**
     * Envio 1/2 da API de Vidas: cria a vida (só CPF) ou completa o cadastro.
     */
    public function enviarVida(array $dados): array
    {
        $body = [];

        $cpf = preg_replace('/\D/', '', (string) ($dados['cpf'] ?? ''));
        if ($cpf !== '') {
            $body['cpf'] = $cpf;
        }
        if (!empty($dados['nome_completo'])) {
            $body['nome_completo'] = trim((string) $dados['nome_completo']);
        }
        if (!empty($dados['email'])) {
            $body['email'] = trim((string) $dados['email']);
        }
        if (!empty($dados['telefone'])) {
            $body['telefone'] = preg_replace('/\D/', '', (string) $dados['telefone']);
        }

        if (empty($body['cpf'])) {
            return ['exec' => false, 'status' => 0, 'message' => 'CPF não informado para a API de Vidas'];
        }

        return $this->request('post', '/vidas', $body);
    }

    /**
     * Consulta uma vida pelo CPF.
     */
    public function consultarVida(string $cpf): array
    {
        $cpf = preg_replace('/\D/', '', $cpf);
        if ($cpf === '') {
            return ['exec' => false, 'status' => 0, 'message' => 'CPF não informado'];
        }

        return $this->request('get', '/vidas/' . $cpf, [], 5);
    }

    /**
     * Normaliza a resposta de GET /vidas/{cpf} para uso no painel.
     *
     * O campo "estado" assume os valores: ativa, bloqueada ou cancelada.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function resumoVida(array $data): array
    {
        $existe = (bool) ($data['existe'] ?? false);
        $estado = $data['estado'] ?? null;

        return [
            'existe' => $existe,
            'ativo' => $existe && $estado === 'ativa',
            'estado' => $estado,
            'nome' => $data['nome'] ?? null,
            'plano' => $data['plano'] ?? null,
            'clube_adicional' => $data['clube_adicional'] ?? null,
            'coberturas' => $data['coberturas'] ?? null,
            'telemedicina_status' => $data['telemedicina_status'] ?? null,
            'entrou_em' => $data['entrou_em'] ?? null,
            'parceiro' => $data['parceiro'] ?? null,
            'ambiente' => $data['ambiente'] ?? null,
        ];
    }

    public function bloquear(string $cpf, ?string $em = null): array
    {
        return $this->acaoVida('bloquear', $cpf, ['em' => $em]);
    }

    public function desbloquear(string $cpf, ?string $em = null): array
    {
        return $this->acaoVida('desbloquear', $cpf, ['em' => $em]);
    }

    public function cancelar(string $cpf, ?string $motivo = null, ?string $em = null): array
    {
        return $this->acaoVida('cancelar', $cpf, ['em' => $em, 'motivo' => $motivo]);
    }

    /**
     * Bloqueio/desbloqueio/cancelamento compartilham o mesmo formato.
     */
    protected function acaoVida(string $acao, string $cpf, array $extras = []): array
    {
        $cpf = preg_replace('/\D/', '', $cpf);
        if ($cpf === '') {
            return ['exec' => false, 'status' => 0, 'message' => 'CPF não informado'];
        }

        $body = ['cpf' => $cpf];
        $body['em'] = $extras['em'] ?? now()->utc()->format('Y-m-d\TH:i:s\Z');
        if (!empty($extras['motivo'])) {
            $body['motivo'] = (string) $extras['motivo'];
        }

        return $this->request('post', '/vidas/' . $acao, $body);
    }

    /**
     * Executa a requisição HTTP para a API de Vidas.
     */
    protected function request(string $method, string $path, array $body = [], ?int $timeout = null): array
    {
        if ($this->token === '') {
            Log::error('Clube Yellow: token da API de Vidas não configurado para o ambiente ' . $this->ambiente . '.');
            return ['exec' => false, 'status' => 0, 'message' => 'Token da API de Vidas não configurado'];
        }

        $url = $this->urlVidas . $path;

        try {
            $client = Http::withToken($this->token)
                ->acceptJson()
                ->asJson()
                ->timeout($timeout ?? $this->timeout);

            $response = strtolower($method) === 'get'
                ? $client->get($url)
                : $client->{$method}($url, $body);

            $status = $response->status();
            $data = $response->json();
            $exec = $response->successful();

            if (!$exec) {
                Log::warning('Clube Yellow: falha na API de Vidas', [
                    'url' => $url,
                    'status' => $status,
                    'response' => $data,
                ]);
            }

            return [
                'exec' => $exec,
                'status' => $status,
                'data' => $data,
                'message' => $exec
                    ? 'Requisição concluída com sucesso'
                    : ($data['message'] ?? $data['error'] ?? 'Falha na API de Vidas (status ' . $status . ')'),
            ];
        } catch (\Throwable $th) {
            Log::error('Clube Yellow: erro ao chamar a API de Vidas', [
                'url' => $url,
                'error' => $th->getMessage(),
            ]);

            return [
                'exec' => false,
                'status' => 0,
                'message' => 'Erro ao comunicar com a API de Vidas: ' . $th->getMessage(),
            ];
        }
    }
}
