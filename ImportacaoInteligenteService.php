<?php

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

/**
 * TASK 005 — Planejamento puro da importacao de malha.
 * Nao le ou escreve no banco; respeita situacao preexistente quando Excel nao a informa.
 */
final class ImportacaoInteligenteService {
    public static function situacaoDestino(array $rotaExcel, ?array $atual): string {
        $valor = $rotaExcel['situacao'] ?? null;
        if ($valor === null || $valor === '') {
            return $atual !== null ? (string)($atual['situacao'] ?? 'Ativa') : 'Ativa';
        }
        if (!in_array($valor, ['Ativa', 'Inativa'], true)) {
            throw new InvalidArgumentException('Situacao invalida na rota ' . (string)($rotaExcel['id'] ?? '?') . '.');
        }
        return $valor;
    }

    /**
     * @return array{itens:array,contagens:array,rotas_calculo:array,rotas_mudadas:array}
     */
    public static function analisar(array $rotasExcel, array $rotasAtuais): array {
        $itens = [];
        $calculo = [];
        $mudadas = [];
        $contagens = ['novas'=>0, 'alteradas'=>0, 'inalteradas'=>0, 'inativadas'=>0, 'recalculo'=>0];
        foreach ($rotasExcel as $rota) {
            $id = (string)$rota['id'];
            $atual = $rotasAtuais[$id] ?? null;
            $destino = self::situacaoDestino($rota, $atual);
            $paradas = $rota['paradas'] ?? [];
            $mudancas = [];
            $recalcular = false;
            $tipo = 'inalterada';
            if ($atual === null) {
                $tipo = 'nova';
                $recalcular = true;
                $mudancas = ['nova', 'paradas', 'duracao'];
                $contagens['novas']++;
            } else {
                // Diferenças estruturais são independentes da data real da semana.
                $mudancas = ImportacaoRotasGuard::diferencas($atual, $rota, null);
                if ($paradas !== [] && ImportacaoRotasGuard::assinaturaParadas($atual['paradas_json'] ?? null)
                    !== ImportacaoRotasGuard::assinaturaParadas($paradas)) {
                    $mudancas[] = 'paradas';
                    $recalcular = true;
                }
                if ($mudancas) {
                    $tipo = $recalcular ? 'alterada_paradas' : 'alterada_cadastro';
                    $contagens['alteradas']++;
                } else {
                    $contagens['inalteradas']++;
                }
            }
            if ($atual !== null && ($atual['situacao'] ?? '') !== 'Inativa' && $destino === 'Inativa') {
                $contagens['inativadas']++;
            }
            if ($recalcular) {
                $contagens['recalculo']++;
                $calculo[] = $rota;
            }
            if ($tipo !== 'inalterada') $mudadas[] = $rota;
            $itens[$id] = [
                'id'=>$id, 'tipo'=>$tipo, 'situacao'=>$destino,
                'mudancas'=>array_values(array_unique($mudancas)), 'recalcular'=>$recalcular
            ];
        }
        return ['itens'=>$itens,'contagens'=>$contagens,'rotas_calculo'=>$calculo,'rotas_mudadas'=>$mudadas];
    }

    /**
     * Token de revisao: vincula a planilha ao estado atual da rota e aos KM/tempo usados.
     * Se o banco mudar entre a previa e a confirmacao, a importacao sera recusada.
     */
    public static function token(array $rotas, array $atuais, array $cache,
                                 string $cd, string $csrf): string {
        if ($csrf === '') throw new RuntimeException('Sessao expirada. Recarregue a pagina.');
        $assinatura = json_encode([$cd, $rotas, $atuais, $cache], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($assinatura === false) throw new RuntimeException('Falha ao calcular a assinatura da importacao.');
        return hash_hmac('sha256', $assinatura, $csrf);
    }
}
