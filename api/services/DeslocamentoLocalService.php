<?php
require_once __DIR__ . "/JornadaPernoite.php";
/**
 * DeslocamentoLocalService — Fase 1, sem chamadas externas.
 * A fonte de KM/minutos e a tabela existente pegada_cache_mbescala.
 * A chave e sempre restrita ao CD efetivo da sessao.
 */
class DeslocamentoLocalService {
    private $conn;

    public function __construct($conn) {
        $this->conn = $conn;
    }

    /**
     * Consulta em memoria o cache de um unico CD. Nao escreve no banco.
     * Correspondencia: rota+loja primeiro; se nao existir, loja do mesmo CD
     * apenas quando todos os registros validos concordarem em KM e minutos.
     * @return array{dados:array,pendencias:array}
     */
    public function consultarRotas(string $siglaCd, array $rotas, bool $bloquear = false): array {
        $stmt = $this->conn->prepare(
            'SELECT id_rota, sigla_loja, endereco, distancia_km, tempo_minutos, lat, lng'
            . ' FROM pegada_cache_mbescala WHERE sigla_cd = ?' . ($bloquear ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$siglaCd]);
        $porRota = [];
        $porLoja = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rota = strtoupper(trim((string)$row['id_rota']));
            $loja = strtoupper(trim((string)$row['sigla_loja']));
            $porRota[$rota][$loja] = $row;
            $porLoja[$loja][] = $row;
        }

        $locaisDivergentes=[];
        if($siglaCd==='CDFT')foreach($porLoja as $sigla=>$rows){
            $end=[];$pts=[];foreach($rows as $r){$e=self::normalizarEndereco($r['endereco']??'');if($e!=='')$end[$e]=true;if(isset($r['lat'],$r['lng']))$pts[number_format((float)$r['lat'],7,'.','').':'.number_format((float)$r['lng'],7,'.','')]=true;}
            if(count($end)>1||count($pts)>1)$locaisDivergentes[$sigla]=true;
        }
        $dados = [];
        $pendencias = [];
        foreach ($rotas as $rota) {
            $idRota = trim((string)($rota['id'] ?? ''));
            $chaveRota = strtoupper($idRota);
            foreach (($rota['paradas'] ?? []) as $parada) {
                $loja = trim((string)($parada['sigla'] ?? ''));
                $chaveLoja = strtoupper($loja);
                if ($idRota === '' || $loja === '') {
                    $pendencias[] = ['rota' => $idRota, 'loja' => $loja, 'motivo' => 'identificacao_ausente'];
                    continue;
                }
                if(isset($locaisDivergentes[$chaveLoja])){$pendencias[]=['rota'=>$idRota,'loja'=>$loja,'motivo'=>'localizacao_divergente'];continue;}
                $linha = $porRota[$chaveRota][$chaveLoja] ?? null;
                if ($linha !== null) {
                    $ep=self::normalizarEndereco($parada['endereco']??'');$ec=self::normalizarEndereco($linha['endereco']??'');
                    if($ep!==''&&$ep!==$ec){$pendencias[]=['rota'=>$idRota,'loja'=>$loja,'motivo'=>'endereco_divergente'];continue;}
                    if (!self::temMetricas($linha)) {
                        $pendencias[] = ['rota' => $idRota, 'loja' => $loja, 'motivo' => 'metricas_incompletas'];
                        continue;
                    }
                } else {
                    $candidatos = array_values(array_filter($porLoja[$chaveLoja] ?? [], [self::class, 'temMetricas']));
                    if (!$candidatos) {
                        $pendencias[] = ['rota' => $idRota, 'loja' => $loja, 'motivo' => 'loja_sem_cadastro'];
                        continue;
                    }
                    // Uma mesma sigla com valores divergentes nunca e resolvida por chute.
                    $assinaturas = [];
                    foreach ($candidatos as $candidato) {
                        $assinaturas[number_format((float)$candidato['distancia_km'], 2, '.', '')
                            . ':' . (int)$candidato['tempo_minutos']] = true;
                    }
                    if (count($assinaturas) !== 1) {
                        $pendencias[] = ['rota' => $idRota, 'loja' => $loja, 'motivo' => 'valores_divergentes'];
                        continue;
                    }
                    // Nao reutilizar uma loja se o endereco mudou explicitamente.
                    $enderecoPlanilha = self::normalizarEndereco($parada['endereco'] ?? '');
                    if ($enderecoPlanilha === '') { $pendencias[]=['rota'=>$idRota,'loja'=>$loja,'motivo'=>'endereco_ausente'];continue; }
                    if ($enderecoPlanilha !== '') {
                        $enderecos = array_unique(array_filter(array_map(
                            fn($c) => self::normalizarEndereco($c['endereco'] ?? ''), $candidatos
                        )));
                        if (count($enderecos) !== 1 || !in_array($enderecoPlanilha, $enderecos, true) || count(array_filter($candidatos,fn($c)=>self::normalizarEndereco($c['endereco']??'')===''))>0) {
                            $pendencias[] = ['rota' => $idRota, 'loja' => $loja, 'motivo' => 'endereco_divergente'];
                            continue;
                        }
                    }
                    $pontos=[];foreach($candidatos as $c){if(isset($c['lat'],$c['lng']))$pontos[number_format((float)$c['lat'],7,'.','').':'.number_format((float)$c['lng'],7,'.','')]=true;}
                    if(count($pontos)>1){$pendencias[]=['rota'=>$idRota,'loja'=>$loja,'motivo'=>'coordenadas_divergentes'];continue;}
                    $linha = $candidatos[0];
                }
                $dados[$idRota][$loja] = [
                    'endereco'=>(string)($linha['endereco']??''),
                    'tempo_minutos' => (int)$linha['tempo_minutos'],
                    'distancia_km' => (float)$linha['distancia_km'],
                    'lat' => $linha['lat'] === null ? null : (float)$linha['lat'],
                    'lng' => $linha['lng'] === null ? null : (float)$linha['lng'],
                ];
            }
        }
        return ['dados' => $dados, 'pendencias' => $pendencias];
    }

    private static function normalizarEndereco($valor): string {
        return strtoupper(preg_replace('/\s+/u', ' ', trim((string)$valor))??'');
    }

    private static function temMetricas(array $linha): bool {
        return $linha['distancia_km'] !== null
            && is_numeric($linha['distancia_km']) && (float)$linha['distancia_km'] >= 0
            && $linha['tempo_minutos'] !== null
            && is_numeric($linha['tempo_minutos']) && (int)$linha['tempo_minutos'] > 0;
    }

    /** Regra preexistente, sem ajustes nesta fase. */
    public static function calcularJornada(string $dataPrimeira, string $horaPrimeira,
                                            string $dataUltima, string $horaUltima): array {
        $tsIni = strtotime("{$dataPrimeira} {$horaPrimeira}");
        $tsFim = strtotime("{$dataUltima} {$horaUltima}");
        if (!$tsIni || !$tsFim || $tsFim < $tsIni) {
            return ['minutos' => 0, 'hm' => '0h 0m', 'decimal' => 0.0];
        }
        $totalMin = intval(($tsFim - $tsIni) / 60);
        $horas = intval($totalMin / 60);
        $minutos = $totalMin % 60;
        return ['minutos' => $totalMin, 'hm' => "{$horas}h {$minutos}m", 'decimal' => round($totalMin / 60, 2)];
    }

    /** Limiar operacional coerente com a alocação. Dias são estimativa, não prova de repouso. */
    public static function detectarPernoite(string $dataPrimeira, string $dataUltima, float $totalHoras = 0): array {
        $limiteDiario = JornadaPernoite::JORNADA_SEGUNDOS / 3600;
        if (JornadaPernoite::exigePlano($dataPrimeira, null, $totalHoras, false)) {
            $dias = ceil($totalHoras / $limiteDiario);
            return [
                'eh_pernoite' => true,
                'qtd_dias' => $dias,
                'motivo' => "Jornada exige {$dias} dias (Total: " . round($totalHoras, 1) . 'h)'
            ];
        }
        return ['eh_pernoite' => false, 'qtd_dias' => 1, 'motivo' => 'Rota normal (dentro do limite diário)'];
    }
}
