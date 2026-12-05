<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Services\ClubeYellowService;
use App\Services\Qlib;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ClubeYellowController extends Controller
{
    /**
     * Gera o link de entrada assinado para o cliente autenticado.
     *
     * O CPF vem sempre do usuário logado (nunca do path/query), evitando que
     * um cliente gere link de entrada para o CPF de outra pessoa.
     */
    public function link(Request $request, ClubeYellowService $clubeYellow): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['exec' => false, 'message' => 'Acesso negado'], 403);
        }

        $cpf = preg_replace('/\D/', '', (string) ($user->cpf ?? ''));
        if (strlen($cpf) !== 11) {
            return response()->json([
                'exec' => false,
                'message' => 'CPF não encontrado. Faça login novamente.',
            ], 422);
        }

        $client = Client::where('cpf', $cpf)->first();
        if (!$client) {
            return response()->json([
                'exec' => false,
                'message' => 'Cliente não encontrado',
            ], 404);
        }

        return $this->gerarLinkParaCliente($client, $clubeYellow);
    }

    /**
     * Gera o link de entrada assinado para um cliente específico.
     *
     * Admin/equipe pode abrir o clube de qualquer cliente; clientes comuns
     * continuam restritos ao próprio cadastro.
     */
    public function linkForClient(Request $request, ClubeYellowService $clubeYellow, string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['exec' => false, 'message' => 'Acesso negado'], 403);
        }

        $client = Client::find($id);
        if (!$client) {
            return response()->json(['exec' => false, 'message' => 'Cliente não encontrado'], 404);
        }

        $isClient = $user->permission_id !== null && (int) $user->permission_id > 5;
        if ($isClient && (string) $user->id !== (string) $client->id) {
            return response()->json(['exec' => false, 'message' => 'Acesso negado'], 403);
        }

        return $this->gerarLinkParaCliente($client, $clubeYellow);
    }

    /**
     * Re-sincroniza a vida e devolve o link assinado do cliente informado.
     */
    private function gerarLinkParaCliente(Client $client, ClubeYellowService $clubeYellow): JsonResponse
    {
        $cpf = preg_replace('/\D/', '', (string) ($client->cpf ?? ''));
        if (strlen($cpf) !== 11) {
            return response()->json([
                'exec' => false,
                'message' => 'Cliente sem CPF válido para gerar o link do clube.',
            ], 422);
        }

        // Reenvio é seguro/idempotente: garante a vida no clube mesmo se um
        // envio anterior falhou. Não bloqueia a geração do link.
        $sync = $clubeYellow->enviarVida(
            ClubeYellowService::dadosDoCliente($client, ClubeYellowService::deveEnviarCompleto($client))
        );
        if (!$sync['exec']) {
            Log::warning('Clube Yellow: re-sincronização da vida falhou antes de gerar o link', [
                'client_id' => $client->id,
                'status' => $sync['status'] ?? null,
                'message' => $sync['message'] ?? null,
            ]);
        }

        $link = $clubeYellow->gerarLinkEntrada($cpf, $client->name);
        if (!$link['exec']) {
            return response()->json([
                'exec' => false,
                'message' => 'Clube indisponível entre em contato com o suporte!',
                'details' => $link['message'] ?? null,
            ], 500);
        }

        return response()->json([
            'exec' => true,
            'data' => [
                'web_smart_link' => $link['link'],
            ],
        ]);
    }

    /**
     * Consulta ao vivo a situação da vida do cliente no Clube Yellow.
     *
     * Retorna estado (ativa/bloqueada/cancelada), plano, coberturas e demais
     * dados da API de Vidas. Usado pelo card do detalhe do cliente.
     */
    public function status(Request $request, ClubeYellowService $clubeYellow, string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['exec' => false, 'message' => 'Acesso negado'], 403);
        }

        $client = Client::find($id);
        if (!$client) {
            return response()->json(['exec' => false, 'message' => 'Cliente não encontrado'], 404);
        }

        // Clientes comuns só podem consultar a própria situação.
        $isClient = $user->permission_id !== null && (int) $user->permission_id > 5;
        if ($isClient && (string) $user->id !== (string) $client->id) {
            return response()->json(['exec' => false, 'message' => 'Acesso negado'], 403);
        }

        $cpf = preg_replace('/\D/', '', (string) ($client->cpf ?? ''));
        if (strlen($cpf) !== 11) {
            return response()->json([
                'exec' => false,
                'clube_yellow' => null,
                'message' => 'Cliente sem CPF válido para consulta no clube',
            ]);
        }

        $consulta = $clubeYellow->consultarVida($cpf);

        if (!$consulta['exec']) {
            Log::warning('Clube Yellow: falha ao consultar a vida', [
                'client_id' => $client->id,
                'status' => $consulta['status'] ?? null,
                'message' => $consulta['message'] ?? null,
            ]);

            return response()->json([
                'exec' => false,
                'clube_yellow' => null,
                'message' => 'Não foi possível consultar o Clube Yellow agora. Tente novamente.',
            ]);
        }

        $data = is_array($consulta['data'] ?? null) ? $consulta['data'] : [];

        $meta = array_merge(ClubeYellowService::resumoVida($data), [
            'exec' => true,
            'status' => $consulta['status'] ?? null,
            'message' => $consulta['message'] ?? null,
            'acao' => 'consulta',
            'ambiente' => $data['ambiente'] ?? (Qlib::qoption('clube_yellow_vidas_ambiente') ?: null),
            'at' => now()->toIso8601String(),
        ]);

        try {
            Qlib::update_usermeta($client->id, 'clube_yellow_vidas', json_encode($meta));
        } catch (\Throwable $th) {
            Log::warning('Clube Yellow: falha ao salvar usermeta da consulta', [
                'client_id' => $client->id,
                'error' => $th->getMessage(),
            ]);
        }

        return response()->json([
            'exec' => true,
            'clube_yellow' => $meta,
            'message' => 'Consulta realizada com sucesso',
        ]);
    }
}
