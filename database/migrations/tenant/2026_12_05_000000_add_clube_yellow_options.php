<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Opções do Clube Yellow Antena+ (link assinado + API de Vidas).
     */
    public function up(): void
    {
        if (!Schema::hasTable('options')) {
            return;
        }

        $ambientePadrao = app()->environment('production') ? 'producao' : 'teste';

        $options = [
            [
                'name' => 'URL do Clube Yellow',
                'url' => 'clube_yellow_url',
                'value' => 'https://antenamais.clubeyellow.com.br',
                'obs' => 'URL base do Clube Yellow Antena+.',
            ],
            [
                'name' => 'Segredo do link de entrada',
                'url' => 'clube_yellow_link_secret',
                'value' => '',
                'obs' => 'Segredo HMAC do link assinado. Fica apenas no servidor; nunca exponha no frontend.',
            ],
            [
                'name' => 'URL da API de Vidas',
                'url' => 'clube_yellow_vidas_url',
                'value' => 'https://aevnipbuvcocdeevbcpx.supabase.co/functions/v1/api-vidas',
                'obs' => 'Base URL da API de Vidas do Clube Yellow.',
            ],
            [
                'name' => 'Ambiente da API de Vidas',
                'url' => 'clube_yellow_vidas_ambiente',
                'value' => $ambientePadrao,
                'obs' => 'valores aceitos: teste ou producao.',
            ],
            [
                'name' => 'Token da API de Vidas - teste',
                'url' => 'clube_yellow_vidas_token_teste',
                'value' => '',
                'obs' => 'Token do ambiente de teste da API de Vidas.',
            ],
            [
                'name' => 'Token da API de Vidas - produção',
                'url' => 'clube_yellow_vidas_token_producao',
                'value' => '',
                'obs' => 'Token do ambiente de produção da API de Vidas.',
            ],
        ];

        $columns = Schema::getColumnListing('options');

        foreach ($options as $option) {
            $exists = DB::table('options')->where('url', $option['url'])->exists();
            if ($exists) {
                continue;
            }

            $data = [
                'name' => $option['name'],
                'url' => $option['url'],
                'value' => $option['value'],
                'tags' => 'clube_yellow',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (in_array('obs', $columns, true)) {
                $data['obs'] = $option['obs'];
            }
            if (in_array('ativo', $columns, true)) {
                $data['ativo'] = 's';
            }
            if (in_array('excluido', $columns, true)) {
                $data['excluido'] = 'n';
            }
            if (in_array('deletado', $columns, true)) {
                $data['deletado'] = 'n';
            }

            DB::table('options')->insert($data);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('options')) {
            return;
        }

        DB::table('options')->whereIn('url', [
            'clube_yellow_url',
            'clube_yellow_link_secret',
            'clube_yellow_vidas_url',
            'clube_yellow_vidas_ambiente',
            'clube_yellow_vidas_token_teste',
            'clube_yellow_vidas_token_producao',
        ])->delete();
    }
};
