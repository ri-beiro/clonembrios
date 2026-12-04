<?php
/**
 * Fase 3 — recálculo EXPLÍCITO das métricas da rota a partir da base local.
 * Não chama API externa, não altera a agenda semanal, as paradas ou as escalas.
 * A prévia é somente leitura; aplicar refaz o cálculo dentro de transação.
 */
require_once __DIR__ . '/DeslocamentoLocalService.php';
require_once __DIR__ . '/ProgramacaoRotaVinculos.php';
require_once __DIR__ . '/OffloadImportacaoService.php';

final class RecalculoRotaService {
    private $conn;
    private string $cd;

    public function __construct($conn, string $siglaCd) {
        $this->conn = $conn;
        $this->cd = $siglaCd;
    }

    /** Retorna um cálculo comparativo sem qualquer alteração no banco. */
    public function previa(string $idRota): array {
        $idRota = self::identificador($idRota);
        $rota = $this->buscarRota($idRota, false);
        $proposta = $this->calcular($rota);
        $impacto = ProgramacaoRotaVinculos::contar($this->conn, $idRota);
        return $this->montarPrevia($rota, $proposta, $impacto);
    }

    /** Confirma somente após refazer as verificações sob lock e validar o token da prévia. */
    public function aplicar(string $idRota, string $token): array {
        $idRota = self::identificador($idRota);
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw new InvalidArgumentException('Faça a prévia antes de confirmar o recálculo.');
        }
        $this->conn->beginTransaction();
        try {
            $rota = $this->buscarRota($idRota, true);
            // Mesmo padrão de bloqueio da Fase 2: primeiro rotas, depois cache.
            // Evita alterar a base de KM/minutos durante a confirmação.
            $stmtLock = $this->conn->prepare('SELECT id FROM pegada_cache_mbescala WHERE sigla_cd = ? FOR UPDATE');
            $stmtLock->execute([$this->cd]);
            $proposta = $this->calcular($rota);
            $impacto = ProgramacaoRotaVinculos::contar($this->conn, $idRota, true);
            $previa = $this->montarPrevia($rota, $proposta, $impacto);
            if (!hash_equals($previa['token'], $token)) {
                throw new RuntimeException('Rota ou KM/minutos alterados após a prévia. Refaça a conferência.');
            }
            if (!$previa['pode_aplicar']) {
                throw new RuntimeException(implode(' ', $previa['bloqueios']));
            }

            // Campos intencionalmente preservados: dia_semana, grupo, situacao,
            // primeira/ultima_loja_data, paradas_json, overrides de escalas e motoristas.
            $stmt = $this->conn->prepare(
                'UPDATE rotas_mbescala SET '
                . 'tempo_pegada_minutos = ?, tempo_pegada_decimal = ?, distancia_cd_loja1_km = ?, '
                . 'horario_saida = ?, duracao_estimada_hs = ?, tempo_jornada_total_minutos = ?, '
                . 'tempo_jornada_total_hm = ?, eh_pernoite_calculado = ?, is_pernoite = ?, '
                . 'motivo_pernoite = ?, qtd_dias_rota = ? '
                . 'WHERE id = ? AND sigla_cd = ?'
            );
            $p = $proposta['campos'];
            $stmt->execute([
                $p['tempo_pegada_minutos'], $p['tempo_pegada_decimal'],
                $p['distancia_cd_loja1_km'], $p['horario_saida'],
                $p['duracao_estimada_hs'], $p['tempo_jornada_total_minutos'],
                $p['tempo_jornada_total_hm'], $p['eh_pernoite_calculado'],
                $p['is_pernoite'], $p['motivo_pernoite'], $p['qtd_dias_rota'],
                $idRota, $this->cd
            ]);
            $this->conn->commit();
            error_log(sprintf('[MBEscala/Recalculo] cd=%s rota=%s campos_alterados=%d',
                preg_replace('/[^A-Z0-9-]/', '', $this->cd), $idRota, count($previa['alteracoes'])));
            return ['status' => 'sucesso', 'msg' => 'Rota recalculada com os dados internos.',
                'rota' => $idRota, 'alteracoes' => $previa['alteracoes']];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            throw $e;
        }
    }

    private static function identificador(string $id): string {
        $id = trim($id);
        if ($id === '' || strlen($id) > 50 || !preg_match('/^[a-zA-Z0-9_-]+$/D', $id)) {
            throw new InvalidArgumentException('Informe um código de rota válido.');
        }
        return $id;
    }

    private function buscarRota(string $id, bool $lock): array {
        $stmt = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ?'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id, $this->cd]);
        $rota = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rota) throw new InvalidArgumentException('Rota não encontrada no CD selecionado.');
        return $rota;
    }

    /** Estrutura independente do banco para facilitar testes de regressão. */
    public static function calcularDasParadas(array $rota, array $metricas): array {
        $paradas = json_decode((string)($rota['paradas_json'] ?? ''), true);
        if (!is_array($paradas) || !$paradas || !array_is_list($paradas) || count($paradas) > 500) {
            throw new InvalidArgumentException('Rota sem sequência válida de paradas. Atualize a planilha antes de recalcular.');
        }
        $sequencia = [];
        foreach ($paradas as $p) {
            if (!is_array($p) || trim((string)($p['sigla'] ?? '')) === '') {
                throw new InvalidArgumentException('Existe parada sem código de loja.');
            }
            $data = self::parseData((string)($p['data'] ?? ''));
            $hora = self::parseHora((string)($p['hora'] ?? ''));
            $sequencia[] = ['sigla' => trim((string)$p['sigla']), 'data' => $data, 'hora' => $hora,
                'ordem' => count($sequencia)];
        }
        usort($sequencia, static fn($a, $b) => strcmp($a['data'].' '.$a['hora'], $b['data'].' '.$b['hora']));
        $primeira = $sequencia[0];
        $ultima = $sequencia[count($sequencia)-1];
        $idRota = (string)$rota['id'];
        $primeiro = $metricas[$idRota][$primeira['sigla']] ?? null;
        $ultimo = $metricas[$idRota][$ultima['sigla']] ?? null;
        if (!$primeiro || !$ultimo || !is_numeric($primeiro['tempo_minutos'] ?? null)
            || !is_numeric($ultimo['tempo_minutos'] ?? null)
            || !is_numeric($primeiro['distancia_km'] ?? null)
            || (int)$primeiro['tempo_minutos'] <= 0 || (int)$ultimo['tempo_minutos'] <= 0
            || (float)$primeiro['distancia_km'] < 0) {
            throw new InvalidArgumentException('KM/minutos ausentes ou inválidos na primeira/última loja. Corrija o cadastro.');
        }
        // Datas historicas nao alteram a recorrencia semanal, mas seus intervalos
        // reais precisam ser preservados: segunda->quarta nunca vira um dia.
        $datas = array_unique(array_column($sequencia, 'data'));
        sort($datas, SORT_STRING);
        $operacao = DeslocamentoLocalService::calcularJornada(
            $primeira['data'], $primeira['hora'], $ultima['data'], $ultima['hora']
        );
        $ida = (int)$primeiro['tempo_minutos'] + 10;
        $retorno = (int)$ultimo['tempo_minutos'] + 10;
        $total = $ida + (int)$operacao['minutos'] + $retorno;
        $decimal = round($total / 60, 2);
        $pernoite = DeslocamentoLocalService::detectarPernoite($primeira['data'], $ultima['data'], $decimal);
        $ehPernoite = $pernoite['eh_pernoite'] ? 1 : 0;
        // Quando houver pernoite, não substituir horário existente por 00:00.
        $saida = (string)($rota['horario_saida'] ?? '00:00:00');
        if (!$ehPernoite) {
            $ts = strtotime('2000-01-01 ' . $primeira['hora']) - $ida * 60;
            $saida = date('H:i:s', $ts);
        }
        $campos = [
            'tempo_pegada_minutos' => $ida,
            'tempo_pegada_decimal' => round($ida / 60, 2),
            'distancia_cd_loja1_km' => round((float)$primeiro['distancia_km'], 2),
            'horario_saida' => $saida,
            'duracao_estimada_hs' => $decimal,
            'tempo_jornada_total_minutos' => $total,
            'tempo_jornada_total_hm' => intval($total / 60) . 'h ' . $total % 60 . 'm',
            'eh_pernoite_calculado' => $ehPernoite,
            'is_pernoite' => $ehPernoite,
            'motivo_pernoite' => $pernoite['motivo'],
            'qtd_dias_rota' => $pernoite['qtd_dias'],
        ];
        return ['campos'=>$campos, 'info'=>['primeira_loja'=>$primeira['sigla'],
            'ultima_loja'=>$ultima['sigla'], 'ida_minutos'=>$ida, 'retorno_minutos'=>$retorno,
            'operacao_minutos'=>(int)$operacao['minutos'], 'distancia_km'=>(float)$primeiro['distancia_km'],
            'paradas'=>count($sequencia), 'dias_distintos'=>count($datas),
            'primeira_hora'=>$primeira['hora'], 'ultima_hora'=>$ultima['hora']]];
    }

    private static function parseData(string $data): string {
        $data = trim($data);
        if ($data === '' || $data === '0000-00-00') throw new InvalidArgumentException('Data de parada ausente ou inválida.');
        // Migração Locaweb salva MM/DD/YY; Excel atual salva YYYY-MM-DD.
        $fmt = str_contains($data, '/') ? (preg_match('/^\d{1,2}\/\d{1,2}\/\d{2}$/', $data) ? '!n/j/y' : '!n/j/Y') : '!Y-m-d';
        $dt = DateTimeImmutable::createFromFormat($fmt, $data);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$dt || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
            throw new InvalidArgumentException('Data de parada inválida: ' . substr($data,0,20));
        }
        return $dt->format('Y-m-d');
    }

    private static function parseHora(string $hora): string {
        $hora = trim($hora);
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) {
            throw new InvalidArgumentException('Horário inválido em parada.');
        }
        return strlen($hora) === 5 ? $hora . ':00' : $hora;
    }

    /**
     * Preserva a descarga ja registrada ao recalcular somente as metricas locais.
     * A janela entre chegadas ja inclui as descargas intermediarias; soma-se
     * uma unica vez a ultima. Alterar produtividade exige a previa de offload.
     */
    public static function incluirOffloadRegistrado(array $rota, array $base): array {
        $paradas = json_decode((string)($rota['paradas_json'] ?? ''), true);
        if (!is_array($paradas) || !$paradas) return $base;
        $comOffload = array_filter($paradas, static fn($p) => is_array($p) && array_key_exists('offload_minutos', $p));
        if (!$comOffload) return $base; // Compatibilidade com rotas anteriores ao offload.
        if (count($comOffload) !== count($paradas)) {
            throw new InvalidArgumentException('Offload registrado incompleto. Revise a previa de offload antes de recalcular.');
        }
        $ordenadas = [];
        foreach ($paradas as $p) {
            // Nao reutilizar descarga calculada com CXS legada de loja.
            OffloadImportacaoService::caixasDaColunaAG($p);
            $min = $p['offload_minutos'];
            if ((!is_int($min) && !(is_string($min) && preg_match('/^\d+$/D', $min)))
                || (float)$min < 0 || (float)$min > 59939) {
                throw new InvalidArgumentException('Offload registrado invalido. Revise antes de recalcular.');
            }
            $ordenadas[] = ['data' => self::parseData((string)($p['data'] ?? '')),
                'hora' => self::parseHora((string)($p['hora'] ?? '')), 'minutos' => (int)$min];
        }
        usort($ordenadas, static fn($a,$b) => strcmp($a['data'].' '.$a['hora'], $b['data'].' '.$b['hora']));
        $extra = $ordenadas[count($ordenadas)-1]['minutos'];
        $total = (int)$base['campos']['tempo_jornada_total_minutos'] + $extra;
        if ($total > 59939) throw new InvalidArgumentException('Duracao com offload excede o limite tecnico.');
        $duracao = round($total / 60, 2);
        $pernoite = DeslocamentoLocalService::detectarPernoite($ordenadas[0]['data'], $ordenadas[count($ordenadas)-1]['data'], $duracao);
        $base['campos']['tempo_jornada_total_minutos'] = $total;
        $base['campos']['tempo_jornada_total_hm'] = intdiv($total,60) . 'h ' . ($total % 60) . 'm';
        $base['campos']['duracao_estimada_hs'] = $duracao;
        $base['campos']['is_pernoite'] = $base['campos']['eh_pernoite_calculado'] = $pernoite['eh_pernoite'] ? 1 : 0;
        $base['campos']['motivo_pernoite'] = $pernoite['motivo'];
        $base['campos']['qtd_dias_rota'] = $pernoite['qtd_dias'];
        $base['info']['offload_ultima_registrado_minutos'] = $extra;
        return $base;
    }

    private function calcular(array $rota): array {
        $paradas = json_decode((string)($rota['paradas_json'] ?? ''), true);
        if (!is_array($paradas) || !$paradas) throw new InvalidArgumentException('Rota sem paradas históricas.');
        $consulta = (new DeslocamentoLocalService($this->conn))->consultarRotas($this->cd, [
            ['id'=>$rota['id'], 'paradas'=>$paradas]
        ]);
        if ($consulta['pendencias']) {
            $p = $consulta['pendencias'][0];
            throw new InvalidArgumentException('Pendência de KM/tempo na loja ' . ($p['loja'] ?? '?')
                . '. Regularize o cadastro de lojas antes de recalcular.');
        }
        return self::incluirOffloadRegistrado($rota, self::calcularDasParadas($rota, $consulta['dados']));
    }

    private function montarPrevia(array $rota, array $proposta, array $impacto): array {
        $novos = $proposta['campos'];
        $antigos = [];
        $alteracoes = [];
        foreach ($novos as $campo => $valor) {
            $antes = $rota[$campo] ?? null;
            $antigos[$campo] = $antes;
            $normalizar = static function($v) {
                if ($v === null) return null;
                if (is_numeric($v)) return round((float)$v, 2);
                return (string)$v;
            };
            if ($normalizar($antes) !== $normalizar($valor)) $alteracoes[] = $campo;
        }
        $bloqueios = [];
        // Se a janela foi editada manualmente e difere do JSON, nunca recalcular
        // silenciosamente usando uma sequência antiga de paradas.
        foreach (['primeira_loja_hora'=>'primeira_hora', 'ultima_loja_hora'=>'ultima_hora'] as $campo=>$origem) {
            $horaAtual = (string)($rota[$campo] ?? '');
            if ($horaAtual !== '' && $horaAtual !== '00:00:00'
                && strlen($horaAtual) >= 5 && substr($horaAtual, 0, 5) !== substr($proposta['info'][$origem],0,5)) {
                $bloqueios[] = 'Janela de loja divergente das paradas históricas. Revise a planilha antes de recalcular.';
                break;
            }
        }
        // Escalas futuras só exigem revisão quando a alteração afeta programação.
        // Ajustes cadastrais de KM ou textos não devem provocar replanejamento.
        // Esta regra NÃO altera o motor de alocação nem grava em escalas_mbescala.
        $camposOperacionais = [
            'horario_saida', 'duracao_estimada_hs', 'tempo_jornada_total_minutos',
            'tempo_pegada_minutos', 'is_pernoite', 'qtd_dias_rota'
        ];
        $alteracoesOperacionais = array_values(array_intersect($alteracoes, $camposOperacionais));
        if ($impacto['futuras'] > 0 && $alteracoesOperacionais) {
            $bloqueios[] = "Existem {$impacto['futuras']} escalas futuras vinculadas e mudanças operacionais (" .
                implode(', ', $alteracoesOperacionais) .
                '). Revise somente as escalas impactadas antes de confirmar.';
        }
        if ($impacto['historicas_ou_canceladas'] > 0 && $alteracoesOperacionais) {
            $bloqueios[] = 'Rota com histórico de viagens. Registre uma revisão versionada da programação antes de alterar '
                . implode(', ', $alteracoesOperacionais) . '.';
        }
        if ((int)($rota['is_pernoite'] ?? 0) !== (int)$novos['is_pernoite']) {
            $bloqueios[] = 'Classificação de pernoite mudaria. Revise a rota manualmente antes do recálculo.';
        }
        if ($novos['is_pernoite'] === 0 && $novos['horario_saida'] === '00:00:00') {
            $bloqueios[] = 'Horário calculado 00:00 exige conferência manual antes de salvar.';
        }
        if (!$alteracoes) $bloqueios[] = 'Os dados calculados já estão atualizados.';
        // Hash vincula snapshot da rota e resultado; não é senha/segredo de API.
        $snapshot = [$this->cd, $rota['id'], $rota['paradas_json'] ?? '',
            $rota['dia_semana'] ?? '', $rota['situacao'] ?? '', $antigos, $novos, $impacto, $proposta['info']];
        return ['status'=>'sucesso', 'rota'=>$rota['id'], 'dia_semana'=>$rota['dia_semana'],
            'atual'=>$antigos, 'proposto'=>$novos, 'detalhes'=>$proposta['info'],
            'alteracoes'=>$alteracoes, 'alteracoes_operacionais'=>$alteracoesOperacionais,
            'revisao_escala_necessaria'=>(array_sum($impacto) > 0 && (bool)$alteracoesOperacionais),
            'escalas_futuras'=>$impacto['futuras'], 'escalas_historicas_ou_canceladas'=>$impacto['historicas_ou_canceladas'],
            'bloqueios'=>$bloqueios,
            'pode_aplicar'=>!$bloqueios, 'token'=>hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE))];
    }
}
