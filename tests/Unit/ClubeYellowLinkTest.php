<?php

use App\Services\ClubeYellowService;

/**
 * Vetor de conferência da documentação do Clube Yellow Antena+.
 *
 * JSON: {"cpf":"52998224725","nome":"Maria Souza","exp":1786500000}
 * Segredo de exemplo: EXEMPLO_NAO_USE_ISTO_e_apenas_para_conferir_a_conta
 */
test('gera a carga base64url esperada pela documentação', function () {
    $json = '{"cpf":"52998224725","nome":"Maria Souza","exp":1786500000}';

    expect(ClubeYellowService::base64UrlEncode($json))
        ->toBe('eyJjcGYiOiI1Mjk5ODIyNDcyNSIsIm5vbWUiOiJNYXJpYSBTb3V6YSIsImV4cCI6MTc4NjUwMDAwMH0');
});

test('assina a carga com HMAC-SHA256 conforme o vetor da documentação', function () {
    $carga = 'eyJjcGYiOiI1Mjk5ODIyNDcyNSIsIm5vbWUiOiJNYXJpYSBTb3V6YSIsImV4cCI6MTc4NjUwMDAwMH0';
    $segredo = 'EXEMPLO_NAO_USE_ISTO_e_apenas_para_conferir_a_conta';

    expect(ClubeYellowService::assinarCarga($carga, $segredo))
        ->toBe('SA_Ig5zNSxj6lIAEtSLiwNTYIIDobYsGLzM1TJQaj3g');
});

test('normaliza vida ativa retornada pela API de Vidas', function () {
    $resumo = ClubeYellowService::resumoVida([
        'existe' => true,
        'cpf' => '11144477735',
        'nome' => 'Titular 11144477735',
        'estado' => 'ativa',
        'plano' => 'clube',
        'clube_adicional' => false,
        'coberturas' => ['rede' => false, 'clube' => true, 'seguros' => false, 'telemedicina' => false],
        'telemedicina_status' => 'sem_cobertura',
        'entrou_em' => '2026-12-05T09:27:32.451687+00:00',
        'parceiro' => 'Antena+ (Mileto)',
        'ambiente' => 'teste',
    ]);

    expect($resumo['existe'])->toBeTrue()
        ->and($resumo['ativo'])->toBeTrue()
        ->and($resumo['estado'])->toBe('ativa')
        ->and($resumo['plano'])->toBe('clube')
        ->and($resumo['ambiente'])->toBe('teste');
});

test('normaliza vida bloqueada e cancelada como inativa', function () {
    $bloqueada = ClubeYellowService::resumoVida(['existe' => true, 'estado' => 'bloqueada']);
    $cancelada = ClubeYellowService::resumoVida(['existe' => true, 'estado' => 'cancelada']);

    expect($bloqueada['existe'])->toBeTrue()
        ->and($bloqueada['ativo'])->toBeFalse()
        ->and($bloqueada['estado'])->toBe('bloqueada')
        ->and($cancelada['ativo'])->toBeFalse()
        ->and($cancelada['estado'])->toBe('cancelada');
});

test('normaliza CPF inexistente no clube', function () {
    $resumo = ClubeYellowService::resumoVida([
        'existe' => false,
        'cpf' => '12345678909',
        'parceiro' => 'Antena+ (Mileto)',
        'ambiente' => 'teste',
    ]);

    expect($resumo['existe'])->toBeFalse()
        ->and($resumo['ativo'])->toBeFalse()
        ->and($resumo['estado'])->toBeNull();
});
