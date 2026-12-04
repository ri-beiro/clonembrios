<?php
declare(strict_types=1);

/**
 * MBEscala / TASK 003 - cadastro central de lojas e regras de offload.
 *
 * Usa exclusivamente as tabelas aditivas da TASK 002 para escrita.
 * Nao modifica pegada_cache_mbescala, rotas_mbescala ou escalas_mbescala.
 * A autenticacao, o CD da sessao e o CSRF sao impostos pelo roteador.
 */
require_once __DIR__ . '/OffloadService.php';

final class OffloadCadastroService
{
    private PDO $conn;
    private string $cd;
    private string $usuario;

    public function __construct(PDO $conn, string $cd, string $usuario)
    {
        if (!preg_match('/^[A-Z0-9_-]{2,10}$/', $cd)) {
            throw new InvalidArgumentException('CD da sessao invalido.');
        }
        $this->conn = $conn;
        $this->cd = $cd;
        $this->usuario = $usuario;
    }

    /** @return array<string,mixed> */
    public function listar(): array
    {
        $tipos = $this->listarTipos();
        $porTipo = [];
        foreach ($tipos as $tipo) {
            $porTipo[(int) $tipo['id']] = $tipo;
        }
        $stmt = $this->conn->prepare(
            'SELECT l.sigla_loja, l.tipo_loja_id, l.caixas_previstas, l.situacao_cadastro,
                    l.fonte_tipo, l.observacao, l.versao_registro, l.updated_at
               FROM lojas_cadastro_mbescala l
              WHERE l.sigla_cd = ?
              ORDER BY l.sigla_loja'
        );
        $stmt->execute([$this->cd]);
        $lojas = [];
        $completos = 0;
        $pendentes = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $loja) {
            $idTipo = $loja['tipo_loja_id'] === null ? null : (int) $loja['tipo_loja_id'];
            $caixas = $loja['caixas_previstas'] === null ? null : (int) $loja['caixas_previstas'];
            $loja['tipo_loja_id'] = $idTipo;
            $loja['caixas_previstas'] = $caixas;
            $loja['versao_registro'] = (int) $loja['versao_registro'];
            $loja['tipo_loja_nome'] = $idTipo !== null ? ($porTipo[$idTipo]['nome'] ?? null) : null;
            $loja['offload_minutos'] = null;
            $loja['offload_motivo'] = null;
            if ($loja['situacao_cadastro'] !== 'Ativa') {
                $loja['offload_motivo'] = 'Cadastro nao ativo.';
            } elseif ($idTipo === null) {
                $loja['offload_motivo'] = 'Tipo de loja nao informado.';
            } elseif ($caixas === null) {
                $loja['offload_motivo'] = 'Caixas previstas nao informadas.';
            } else {
                $tipo = $porTipo[$idTipo] ?? null;
                if ($tipo === null || !(bool) $tipo['ativo'] || $tipo['regra_id'] === null) {
                    $loja['offload_motivo'] = 'Tipo ou regra de offload indisponivel.';
                } else {
                    try {
                        $result = OffloadService::calcular($caixas, [
                            'ativo' => 1,
                            'unidade' => $tipo['unidade'],
                            'caixas_por_hora' => $tipo['caixas_por_hora'],
                            'tempo_por_caixa' => $tipo['tempo_por_caixa'],
                            'minutos_fixos' => $tipo['minutos_fixos'],
                        ]);
                        $loja['offload_minutos'] = $result['total_minutos'];
                        $loja['regra_versao'] = $tipo['regra_versao'];
                    } catch (InvalidArgumentException $e) {
                        $loja['offload_motivo'] = $e->getMessage();
                    }
                }
            }
            if ($loja['offload_minutos'] !== null) {
                $completos++;
            } else {
                $pendentes++;
            }
            $lojas[] = $loja;
        }
        $stmt = $this->conn->prepare('SELECT COUNT(DISTINCT sigla_loja) FROM pegada_cache_mbescala WHERE sigla_cd = ?');
        $stmt->execute([$this->cd]);
        $totalNoCache = (int) $stmt->fetchColumn();
        return [
            'status' => 'sucesso', 'tipos' => $tipos, 'lojas' => $lojas,
            'resumo' => [
                'lojas_no_cache' => $totalNoCache,
                'cadastradas_offload' => count($lojas),
                'com_offload' => $completos,
                'pendentes' => $pendentes,
            ],
            'aviso' => 'Offload disponivel para previa por rota. A duracao so muda mediante confirmacao explicita no cadastro de rotas; escalas permanecem inalteradas.',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function listarTipos(): array
    {
        $stmt = $this->conn->query(
            'SELECT t.id, t.nome, t.descricao, t.ativo,
                    r.id AS regra_id, r.versao AS regra_versao, r.unidade,
                    r.caixas_por_hora, r.tempo_por_caixa, r.minutos_fixos
               FROM tipos_loja_mbescala t
               LEFT JOIN regras_offload_mbescala r ON r.tipo_loja_id = t.id AND r.ativo = 1
              ORDER BY t.nome'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['ativo'] = (int) $r['ativo'] === 1;
            $r['regra_id'] = $r['regra_id'] === null ? null : (int) $r['regra_id'];
            $r['regra_versao'] = $r['regra_versao'] === null ? null : (int) $r['regra_versao'];
            $r['caixas_por_hora'] = $r['caixas_por_hora'] === null ? null : (float) $r['caixas_por_hora'];
            $r['tempo_por_caixa'] = $r['tempo_por_caixa'] === null ? null : (float) $r['tempo_por_caixa'];
            $r['minutos_fixos'] = $r['minutos_fixos'] === null ? null : (int) $r['minutos_fixos'];
        }
        unset($r);
        return $rows;
    }

    /** @param mixed $value */
    private static function inteiro($value, string $nome, int $limite, bool $nullable = false): ?int
    {
        if ($nullable && ($value === null || $value === '')) {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/D', $value))) {
            throw new InvalidArgumentException("{$nome} deve ser inteiro nao negativo.");
        }
        if ((float) $value > $limite || (float) $value < 0) {
            throw new InvalidArgumentException("{$nome} fora do limite permitido.");
        }
        return (int) $value;
    }

    /** @param mixed $value */
    private static function decimalPositivo($value, string $nome, float $limite, int $casas): float
    {
        if ((!is_int($value) && !is_float($value) && !(is_string($value) && preg_match('/^\d+(\.\d+)?$/D', $value)))
            || !is_numeric($value)) {
            throw new InvalidArgumentException("{$nome} deve ser numerico.");
        }
        $num = (float) $value;
        if (!is_finite($num) || $num <= 0 || $num > $limite || $num !== round($num, $casas)) {
            throw new InvalidArgumentException("{$nome} deve ser positivo, com ate {$casas} casas decimais.");
        }
        return $num;
    }

    /** @param array<string,mixed> $input */
    public function salvarLoja(array $input): array
    {
        $sigla = strtoupper(trim((string) ($input['sigla_loja'] ?? '')));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/D', $sigla)) {
            throw new InvalidArgumentException('Informe o codigo da loja valido (maximo 50 caracteres).');
        }
        if (!array_key_exists('tipo_loja_id', $input) || !array_key_exists('caixas_previstas', $input)) {
            throw new InvalidArgumentException('Informe tipo de loja e caixas previstas (podem ficar vazios se pendente).');
        }
        $tipoId = self::inteiro($input['tipo_loja_id'], 'Tipo de loja', 2147483647, true);
        if ($tipoId === 0) {
            throw new InvalidArgumentException('Tipo de loja invalido.');
        }
        $caixas = self::inteiro($input['caixas_previstas'], 'Caixas previstas', 1000000, true);
        $versaoEsperada = self::inteiro($input['versao_registro'] ?? null, 'Versao do cadastro', 2147483647);
        $situacao = (string) ($input['situacao_cadastro'] ?? 'Pendente');
        if (!in_array($situacao, ['Pendente', 'Ativa', 'Inativa'], true)) {
            throw new InvalidArgumentException('Situacao de cadastro invalida.');
        }
        if ($situacao === 'Ativa' && ($tipoId === null || $caixas === null)) {
            throw new InvalidArgumentException('Para ativar, informe o tipo e as caixas previstas.');
        }
        $observacao = trim((string) ($input['observacao'] ?? ''));
        if (preg_match_all('/./us', $observacao) > 500) {
            throw new InvalidArgumentException('Observacao deve ter no maximo 500 caracteres.');
        }

        $this->conn->beginTransaction();
        try {
            $stmt = $this->conn->prepare(
                'SELECT id FROM pegada_cache_mbescala WHERE sigla_cd = ? AND sigla_loja = ? LIMIT 1'
            );
            $stmt->execute([$this->cd, $sigla]);
            if (!$stmt->fetchColumn()) {
                throw new InvalidArgumentException('Loja nao encontrada no cadastro de rotas deste CD. Cadastre a loja na rota primeiro.');
            }
            if ($tipoId !== null) {
                $stmt = $this->conn->prepare('SELECT ativo FROM tipos_loja_mbescala WHERE id = ? FOR UPDATE');
                $stmt->execute([$tipoId]);
                $tipoAtivo = $stmt->fetchColumn();
                if ($tipoAtivo === false || (int) $tipoAtivo !== 1) {
                    throw new InvalidArgumentException('Tipo de loja inexistente ou inativo.');
                }
            }
            $stmt = $this->conn->prepare(
                'SELECT id, tipo_loja_id, caixas_previstas, situacao_cadastro, observacao, versao_registro
                   FROM lojas_cadastro_mbescala
                  WHERE sigla_cd = ? AND sigla_loja = ? FOR UPDATE'
            );
            $stmt->execute([$this->cd, $sigla]);
            $antigo = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ((int) ($antigo['versao_registro'] ?? 0) !== $versaoEsperada) {
                throw new RuntimeException('Este cadastro mudou depois que voce abriu a tela. Atualize e tente novamente.');
            }
            if ($antigo && (int) ($antigo['tipo_loja_id'] ?? 0) === ($tipoId ?? 0)
                && ($antigo['caixas_previstas'] === null ? null : (int) $antigo['caixas_previstas']) === $caixas
                && $antigo['situacao_cadastro'] === $situacao
                && (string) ($antigo['observacao'] ?? '') === $observacao) {
                $this->conn->commit();
                return ['status' => 'sucesso', 'msg' => 'Cadastro ja estava atualizado. Nenhuma gravacao necessaria.', 'alterou' => false];
            }
            $usr = $this->conn->prepare('SELECT id FROM usuarios_mbescala WHERE username = ? LIMIT 1');
            $usr->execute([$this->usuario]);
            $idUsuario = $usr->fetchColumn();
            $idUsuario = $idUsuario === false ? null : (int) $idUsuario;
            if ($antigo === null) {
                $stmt = $this->conn->prepare(
                    'INSERT INTO lojas_cadastro_mbescala
                         (sigla_cd, sigla_loja, tipo_loja_id, caixas_previstas, situacao_cadastro,
                          fonte_tipo, observacao, versao_registro, alterado_por_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)'
                );
                $stmt->execute([$this->cd, $sigla, $tipoId, $caixas, $situacao,
                    $tipoId === null ? 'Nao_classificado' : 'Manual', $observacao ?: null, $idUsuario]);
            } else {
                $stmt = $this->conn->prepare(
                    'UPDATE lojas_cadastro_mbescala
                        SET tipo_loja_id = ?, caixas_previstas = ?, situacao_cadastro = ?,
                            fonte_tipo = ?, observacao = ?, alterado_por_id = ?,
                            versao_registro = versao_registro + 1
                      WHERE id = ? AND sigla_cd = ?'
                );
                $stmt->execute([$tipoId, $caixas, $situacao,
                    $tipoId === null ? 'Nao_classificado' : 'Manual', $observacao ?: null,
                    $idUsuario, $antigo['id'], $this->cd]);
            }
            $this->conn->commit();
            error_log('[MBEscala/Offload] cadastro_loja atualizado cd=' . $this->cd . ' loja=' . $sigla);
            return ['status' => 'sucesso', 'msg' => 'Tipo e caixas cadastrados. Rotas e escalas nao foram recalculadas.', 'alterou' => true];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $input */
    public function salvarRegra(array $input): array
    {
        $tipoId = self::inteiro($input['tipo_loja_id'] ?? null, 'Tipo de loja', 2147483647);
        if ($tipoId === null || $tipoId === 0) {
            throw new InvalidArgumentException('Tipo de loja invalido.');
        }
        $regraEsperada = self::inteiro($input['regra_id_atual'] ?? null, 'Versao esperada da regra', 2147483647);
        $unidade = (string) ($input['unidade'] ?? 'undefined');
        if (!in_array($unidade, ['boxes_per_hour','seconds_per_box','minutes_per_box','undefined'], true)) {
            throw new InvalidArgumentException('Unidade de offload invalida.');
        }
        $fixos = self::inteiro($input['minutos_fixos'] ?? null, 'Minutos fixos', 1440);
        $caixasHora = null;
        $tempoCaixa = null;
        if ($unidade === 'boxes_per_hour') {
            $caixasHora = self::decimalPositivo($input['caixas_por_hora'] ?? null, 'Caixas por hora', 999999999.999, 3);
        } elseif ($unidade === 'seconds_per_box' || $unidade === 'minutes_per_box') {
            $tempoCaixa = self::decimalPositivo($input['tempo_por_caixa'] ?? null, 'Tempo por caixa', 99999999.9999, 4);
        }
        $this->conn->beginTransaction();
        try {
            // Trava sempre o mesmo pai antes de pesquisar/criar versoes.
            $stmt = $this->conn->prepare('SELECT ativo FROM tipos_loja_mbescala WHERE id = ? FOR UPDATE');
            $stmt->execute([$tipoId]);
            $ativo = $stmt->fetchColumn();
            if ($ativo === false || (int) $ativo !== 1) {
                throw new InvalidArgumentException('Tipo de loja inexistente ou inativo.');
            }
            $stmt = $this->conn->prepare(
                'SELECT id, versao, unidade, caixas_por_hora, tempo_por_caixa, minutos_fixos, vigente_desde
                   FROM regras_offload_mbescala
                  WHERE tipo_loja_id = ? AND ativo = 1 FOR UPDATE'
            );
            $stmt->execute([$tipoId]);
            $atual = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ((int) ($atual['id'] ?? 0) !== $regraEsperada) {
                throw new RuntimeException('A regra foi alterada por outro usuario. Atualize a tela antes de salvar.');
            }
            if ($atual && $atual['unidade'] === $unidade
                && ($atual['caixas_por_hora'] === null ? null : (float) $atual['caixas_por_hora']) === $caixasHora
                && ($atual['tempo_por_caixa'] === null ? null : (float) $atual['tempo_por_caixa']) === $tempoCaixa
                && (int) $atual['minutos_fixos'] === $fixos) {
                $this->conn->commit();
                return ['status' => 'sucesso', 'msg' => 'Regra ja estava atualizada.', 'alterou' => false];
            }
            if ($atual) {
                $stmt = $this->conn->prepare(
                    'UPDATE regras_offload_mbescala
                        SET ativo = 0,
                            vigente_ate = CASE WHEN NOW() > vigente_desde THEN NOW()
                                               ELSE DATE_ADD(vigente_desde, INTERVAL 1 SECOND) END
                      WHERE id = ? AND tipo_loja_id = ?'
                );
                $stmt->execute([(int) $atual['id'], $tipoId]);
            }
            $stmt = $this->conn->prepare(
                'SELECT COALESCE(MAX(versao), 0) + 1 FROM regras_offload_mbescala WHERE tipo_loja_id = ?'
            );
            $stmt->execute([$tipoId]);
            $versao = (int) $stmt->fetchColumn();
            $stmt = $this->conn->prepare(
                'INSERT INTO regras_offload_mbescala
                    (tipo_loja_id, versao, unidade, caixas_por_hora, tempo_por_caixa, minutos_fixos, ativo)
                 VALUES (?, ?, ?, ?, ?, ?, 1)'
            );
            $stmt->execute([$tipoId, $versao, $unidade, $caixasHora, $tempoCaixa, $fixos]);
            $this->conn->commit();
            error_log('[MBEscala/Offload] regra atualizada tipo_id=' . $tipoId . ' versao=' . $versao);
            return [
                'status' => 'sucesso', 'msg' => 'Nova versao da regra salva. Nenhuma rota existente foi recalculada.',
                'alterou' => true, 'versao' => $versao,
            ];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }
    }
}
