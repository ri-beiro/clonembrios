<?php
declare(strict_types=1);

/**
 * TASK 011: concilia as paradas do Excel com CXS, tipo e offload do cadastro.
 * Os horarios do Excel sao CHEGADAS, nao estimativas de deslocamento entre lojas.
 * O intervalo entre chegadas ja contempla as descargas anteriores; somente a
 * descarga da ultima loja acrescenta minutos a duracao total da rota.
 * Sem gravacao e sem chamadas a API de mapas.
 */
require_once __DIR__ . '/OffloadService.php';

final class OffloadImportacaoService
{
    /** Consulta em lotes, sempre filtrando o CD da sessao. */
    public static function carregarCadastro(PDO $conn, string $cd, array $rotas, bool $lock = false): array
    {
        $codigos = [];
        foreach ($rotas as $rota) {
            foreach (($rota['paradas'] ?? []) as $parada) {
                if (is_array($parada)) {
                    $codigo = strtoupper(trim((string)($parada['sigla'] ?? '')));
                    if ($codigo !== '') $codigos[$codigo] = true;
                }
            }
        }
        $cadastros = [];
        $codigos = array_keys($codigos);
        sort($codigos, SORT_STRING);
        foreach (array_chunk($codigos, 300) as $lote) {
            $marks = implode(',', array_fill(0, count($lote), '?'));
            $stmt = $conn->prepare(
                'SELECT l.sigla_loja, l.situacao_cadastro, l.tipo_loja_id,
                        l.caixas_previstas, l.versao_registro,
                        t.nome AS tipo_nome, t.ativo AS tipo_ativo,
                        o.id AS regra_id, o.versao AS regra_versao, o.unidade,
                        o.caixas_por_hora, o.tempo_por_caixa, o.minutos_fixos
                   FROM lojas_cadastro_mbescala l
              LEFT JOIN tipos_loja_mbescala t ON t.id = l.tipo_loja_id
              LEFT JOIN regras_offload_mbescala o ON o.tipo_loja_id = t.id AND o.ativo = 1
                  WHERE l.sigla_cd = ? AND l.sigla_loja IN (' . $marks . ')'
                . ($lock ? ' FOR UPDATE' : '')
            );
            $stmt->execute(array_merge([$cd], $lote));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
                $cadastros[strtoupper(trim((string)$linha['sigla_loja']))] = $linha;
            }
        }
        ksort($cadastros, SORT_STRING);
        return $cadastros;
    }

    /** V97: Pendente por falta de CXS padrao nao impede CXS explicita por entrega.
     * Nao altera a situacao da loja; inativos, tipos e regras ausentes continuam bloqueados.
     * A validade numerica da CXS e da produtividade e verificada pelo calculador.
     */
    public static function permiteOffloadParada(array $cad, bool $temCxsParada): bool
    {
        $situacao = $cad['situacao_cadastro'] ?? '';
        return ($situacao === 'Ativa' || ($situacao === 'Pendente' && $temCxsParada && ($cad['caixas_previstas'] ?? null) === null))
            && (int)($cad['tipo_ativo'] ?? 0) === 1
            && ($cad['tipo_loja_id'] ?? null) !== null
            && ($cad['regra_id'] ?? null) !== null;
    }

    /** A origem persistida deve ser AG; a importacao recebe a quantidade explicita da planilha.
     * A ausencia de marcador so e admitida na entrada da importacao legada, nunca em rota gravada.
     */
    public static function caixasDaColunaAG(array $parada, bool $importacao = false, bool $exigirPositiva = false): int
    {
        $fonte = $parada['fonte_cxs'] ?? null;
        if ($fonte !== 'excel_coluna_ag' && !($importacao && !array_key_exists('fonte_cxs', $parada))) {
            throw new InvalidArgumentException('CXS sem origem comprovada na coluna AG do Cadastro de Rotas.');
        }
        $valor = $parada['caixas_previstas'] ?? null;
        if ((!is_int($valor) && !(is_string($valor) && preg_match('/^(?:0|[1-9][0-9]{0,6})$/D', $valor)))
            || (int)$valor < ($exigirPositiva ? 1 : 0) || (int)$valor > 1000000) {
            throw new InvalidArgumentException('CXS ausente, invalida' . ($exigirPositiva ? ' ou zero' : '') . ' na coluna AG do Cadastro de Rotas.');
        }
        return (int)$valor;
    }

    /**
     * @return array{paradas:array,offload_ultima:int,offload_total:int,previsao:array}
     */
    public static function calcularRota(array $rota, array $cadastros, bool $exigirCxsDaPlanilha = false): array
    {
        $id = (string)($rota['id'] ?? '?');
        $paradas = $rota['paradas'] ?? [];
        if (!is_array($paradas) || !$paradas || !array_is_list($paradas)) {
            throw new InvalidArgumentException('Rota ' . $id . ': nao ha paradas para prever offload.');
        }
        if (count($paradas) > 500) throw new InvalidArgumentException('Rota ' . $id . ': excesso de paradas.');
        $ordenadas = [];
        foreach ($paradas as $i => $p) {
            if (!is_array($p)) throw new InvalidArgumentException('Rota ' . $id . ': parada invalida.');
            $sigla = strtoupper(trim((string)($p['sigla'] ?? '')));
            $cad = $cadastros[$sigla] ?? null;
            if ($cad === null) throw new InvalidArgumentException("Rota {$id}, loja {$sigla}: sem cadastro de CXS/tipo.");
            if (!self::permiteOffloadParada($cad, array_key_exists('caixas_previstas', $p))) {
                throw new InvalidArgumentException("Rota {$id}, loja {$sigla}: cadastre e ative tipo e regra de offload.");
            }
            // A quantidade central nunca e fonte de CXS. O argumento legado
            // continua aceito por compatibilidade, mas nao desativa esta regra.
            try {
                $cxs = self::caixasDaColunaAG($p, true);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Rota {$id}, loja {$sigla}: " . $e->getMessage());
            }
            try {
                $offload = OffloadService::calcular($cxs, [
                    'ativo' => 1,
                    'unidade' => $cad['unidade'],
                    'caixas_por_hora' => $cad['caixas_por_hora'],
                    'tempo_por_caixa' => $cad['tempo_por_caixa'],
                    'minutos_fixos' => $cad['minutos_fixos'],
                ])['total_minutos'];
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Rota {$id}, loja {$sigla}: " . $e->getMessage());
            }
            $data = trim((string)($p['data'] ?? ''));
            $hora = trim((string)($p['hora'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data)
                || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) {
                throw new InvalidArgumentException("Rota {$id}, loja {$sigla}: data/hora de chegada invalida.");
            }
            $chegada = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',
                $data . ' ' . (strlen($hora) === 5 ? $hora . ':00' : $hora), new DateTimeZone('UTC'));
            $erros = DateTimeImmutable::getLastErrors();
            if (!$chegada || ($erros && ($erros['warning_count'] || $erros['error_count']))) {
                throw new InvalidArgumentException("Rota {$id}, loja {$sigla}: data de chegada invalida.");
            }
            $saida = $chegada->modify('+' . $offload . ' minutes');
            $p['offload_minutos'] = $offload;
            $p['caixas_previstas'] = $cxs;
            $p['fonte_cxs'] = 'excel_coluna_ag';
            $p['tipo_loja_id'] = (int)$cad['tipo_loja_id'];
            $p['tipo_loja'] = (string)$cad['tipo_nome'];
            $p['regra_versao'] = (int)$cad['regra_versao'];
            $p['cadastro_versao'] = (int)$cad['versao_registro'];
            $p['previsao_chegada'] = $chegada->format('Y-m-d H:i:s');
            $p['previsao_saida'] = $saida->format('Y-m-d H:i:s');
            $ordenadas[] = ['indice'=>$i, 'chegada'=>$chegada, 'saida'=>$saida, 'parada'=>$p];
        }
        usort($ordenadas, static fn($a,$b) => $a['chegada'] <=> $b['chegada']);
        foreach ($ordenadas as $i => $item) {
            if ($i === 0) continue;
            $antes = $ordenadas[$i - 1];
            // Nao presumir deslocamento loja->loja a partir de distancias CD->loja.
            if ($antes['saida'] >= $item['chegada']) {
                throw new InvalidArgumentException('Rota ' . $id . ': a descarga da loja '
                    . $antes['parada']['sigla'] . ' termina depois ou no horario de chegada da loja '
                    . $item['parada']['sigla'] . '. Revise CXS e os horarios da planilha.');
            }
        }
        $total = 0;
        $saidaOriginal = $paradas;
        $previa = [];
        foreach ($ordenadas as $item) {
            $p = $item['parada'];
            $saidaOriginal[$item['indice']] = $p;
            $total += $p['offload_minutos'];
            $previa[] = [
                'loja'=>$p['sigla'], 'caixas'=>$p['caixas_previstas'],
                'tipo'=>$p['tipo_loja'], 'offload_minutos'=>$p['offload_minutos'],
                'chegada'=>$p['previsao_chegada'], 'fim_descarga'=>$p['previsao_saida'],
            ];
        }
        return [
            'paradas'=>$saidaOriginal,
            'offload_ultima'=>(int)end($ordenadas)['parada']['offload_minutos'],
            'offload_total'=>$total,
            'previsao'=>$previa,
        ];
    }

    /** Integra alteracoes somente de offload ao plano seletivo da TASK 005. */
    public static function integrarAnalise(array $analise, array $rotas, array $atuais, array $previsoes): array
    {
        foreach ($rotas as $rota) {
            $id = (string)$rota['id'];
            if (!isset($previsoes[$id])) continue;
            if (!self::offloadDiferente($atuais[$id] ?? null, $previsoes[$id])) continue;
            $item = &$analise['itens'][$id];
            if ($item['tipo'] === 'inalterada') {
                $item['tipo'] = 'alterada_offload';
                $analise['contagens']['inalteradas']--;
                $analise['contagens']['alteradas']++;
                $analise['rotas_mudadas'][] = $rota;
            }
            if (!$item['recalcular']) {
                $item['recalcular'] = true;
                $analise['contagens']['recalculo']++;
                $analise['rotas_calculo'][] = $rota;
            }
            $item['mudancas'][] = 'offload';
            $item['mudancas'] = array_values(array_unique($item['mudancas']));
            unset($item);
        }
        return $analise;
    }

    /** Comparacao apenas das informacoes derivadas de offload, sem datas absolutas. */
    public static function offloadDiferente(?array $rotaAtual, array $enriquecida): bool
    {
        if ($rotaAtual === null) return true;
        $originais = json_decode((string)($rotaAtual['paradas_json'] ?? ''), true);
        if (!is_array($originais) || count($originais) !== count($enriquecida['paradas'])) return true;
        foreach ($enriquecida['paradas'] as $i => $p) {
            $antiga = $originais[$i] ?? null;
            if (!is_array($antiga)) return true;
            foreach (['offload_minutos', 'caixas_previstas', 'fonte_cxs', 'tipo_loja_id', 'regra_versao', 'cadastro_versao'] as $campo) {
                if (!array_key_exists($campo, $antiga) || (string)$antiga[$campo] !== (string)($p[$campo] ?? '')) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Recalcula apenas se a duracao atual representa a ultima previsao gerada. */
    public static function validarSemAjusteManual(array $atual, array $base, array $proposta): void
    {
        $id = (string)$atual['id'];
        $paradas = json_decode((string)($atual['paradas_json'] ?? ''), true);
        $ultimoAntigo = null;
        if (is_array($paradas) && $paradas) {
            usort($paradas, static fn($a,$b) => strcmp(($a['data'] ?? '').' '.($a['hora'] ?? ''),
                ($b['data'] ?? '').' '.($b['hora'] ?? '')));
            $ultimoAntigo = end($paradas)['offload_minutos'] ?? null;
        }
        $baseAnterior = (int)$base['tempo_jornada_total_minutos'];
        $estimadoAnterior = $baseAnterior + (int)($ultimoAntigo ?? 0);
        $atualMin = (int)($atual['tempo_jornada_total_minutos'] ?? -1);
        $horasAtuais = $atual['duracao_estimada_hs'] ?? null;
        $horasDivergentes = is_numeric($horasAtuais) && (float)$horasAtuais > 0
            && (int)round((float)$horasAtuais * 100) !== (int)round($estimadoAnterior / 60 * 100);
        if (($atualMin > 0 && abs($atualMin - $estimadoAnterior) > 1) || $horasDivergentes) {
            throw new RuntimeException('Rota ' . $id . ': duracao atual diverge do calculo registrado (possivel ajuste manual). Revise antes de importar.');
        }
        if ((int)($atual['is_pernoite'] ?? 0) === 0
            && substr((string)($atual['horario_saida'] ?? ''),0,5) !== substr((string)$base['horario_saida'],0,5)) {
            throw new RuntimeException('Rota ' . $id . ': horario de saida ajustado manualmente. Revise antes de importar.');
        }
    }
}
