<?php
declare(strict_types=1);

/**
 * TASK 010 — Classificacao incremental de tipos de loja a partir do Excel de offload.
 *
 * Apenas tipo_loja_id, fonte_tipo, situacao_cadastro (quando ambos tipo e CXS
 * tornam o cadastro completo) e auditoria sao alterados. Nenhuma duracao,
 * rota, distancia, KM, escala ou regra global e modificada.
 */
final class OffloadTiposImportacaoService
{
    private PDO $conn;
    private string $cd;
    private string $usuario;
    private string $csrf;

    public function __construct(PDO $conn, string $cd, string $usuario, string $csrf)
    {
        if (!preg_match('/^[A-Z0-9_-]{2,10}$/D', $cd) || $csrf === '') {
            throw new InvalidArgumentException('Sessao ou CD invalidos. Recarregue a pagina.');
        }
        $this->conn = $conn;
        $this->cd = $cd;
        $this->usuario = $usuario;
        $this->csrf = $csrf;
    }

    /**
     * A planilha e lida no browser. O backend nao confia em IDs recebidos:
     * resolve os tipos exclusivamente por nome ativo no MySQL e valida o CD.
     * As flags de conflito nunca autorizam escrita; somente a bloqueiam.
     * @return array<int,array<string,mixed>>
     */
    public static function normalizarLinhas(array $linhas): array
    {
        if (!$linhas || !array_is_list($linhas) || count($linhas) > 2500) {
            throw new InvalidArgumentException('Informe de 1 a 2500 lojas na classificacao.');
        }
        $porCodigo = [];
        foreach ($linhas as $linha) {
            if (!is_array($linha)) throw new InvalidArgumentException('Linha de tipo de loja invalida.');
            $codigo = strtoupper(trim((string)($linha['sigla_loja'] ?? '')));
            if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/D', $codigo)) {
                throw new InvalidArgumentException('Codigo de loja invalido na classificacao.');
            }
            foreach (['tem_atual', 'tem_antigo', 'conflito_excel'] as $flag) {
                if (!isset($linha[$flag]) || !is_bool($linha[$flag])) {
                    throw new InvalidArgumentException('Indicadores incompletos para a loja ' . $codigo . '.');
                }
            }
            if (isset($linha['tipo_atual']) && !is_string($linha['tipo_atual'])) {
                throw new InvalidArgumentException('Tipo atualizado invalido para ' . $codigo . '.');
            }
            if (isset($linha['tipo_antigo']) && !is_string($linha['tipo_antigo'])) {
                throw new InvalidArgumentException('Tipo anterior invalido para ' . $codigo . '.');
            }
            $atual = trim((string)($linha['tipo_atual'] ?? ''));
            $antigo = trim((string)($linha['tipo_antigo'] ?? ''));
            if (strlen($atual) > 160 || strlen($antigo) > 160) {
                throw new InvalidArgumentException('Nome de tipo de loja muito longo: ' . $codigo);
            }
            $normal = [
                'sigla_loja' => $codigo,
                'tipo_atual' => $atual,
                'tipo_antigo' => $antigo,
                'tem_atual' => $linha['tem_atual'],
                'tem_antigo' => $linha['tem_antigo'],
                'conflito_excel' => $linha['conflito_excel'],
            ];
            if (isset($porCodigo[$codigo]) && $porCodigo[$codigo] !== $normal) {
                throw new InvalidArgumentException('Classificacoes inconsistentes para ' . $codigo . '.');
            }
            $porCodigo[$codigo] = $normal;
        }
        ksort($porCodigo, SORT_STRING);
        return array_values($porCodigo);
    }

    /**
     * Funcao pura: decisao deterministica, isolavel por testes.
     * @param ?array<string,mixed> $cadastro
     * @param array<string,array{id:int,ativo:bool}> $tiposPorNome
     * @return array{acao:string,motivo:string,tipo_id:?int,situacao:string,pendente_cxs:bool}
     */
    public static function decidir(array $linha, bool $noCache, ?array $cadastro, array $tiposPorNome): array
    {
        $situacao = (string)($cadastro['situacao_cadastro'] ?? 'Pendente');
        $caixas = $cadastro['caixas_previstas'] ?? null;
        $base = ['acao' => 'ignorar', 'motivo' => '', 'tipo_id' => null,
            'situacao' => $situacao, 'pendente_cxs' => $caixas === null];
        if (!$noCache) return array_replace($base, ['motivo' => 'Loja fora do cadastro deste CD']);
        if (!$linha['tem_atual']) return array_replace($base, ['motivo' => 'Sem classificacao na lista atualizada']);
        if (!$linha['tipo_atual']) return array_replace($base, ['motivo' => 'Tipo atualizado desconhecido']);
        if ($linha['conflito_excel'] || ($linha['tem_antigo'] &&
            (!$linha['tipo_antigo'] || $linha['tipo_antigo'] !== $linha['tipo_atual']))) {
            return array_replace($base, ['motivo' => 'Conflito entre as listas ou duplicidade no Excel']);
        }
        $tipo = $tiposPorNome[$linha['tipo_atual']] ?? null;
        if (!$tipo || !$tipo['ativo']) {
            return array_replace($base, ['motivo' => 'Tipo de loja inexistente ou inativo no banco']);
        }
        if ($cadastro !== null && $cadastro['tipo_loja_id'] !== null) {
            return array_replace($base, ['acao' => 'manter',
                'motivo' => (int)$cadastro['tipo_loja_id'] === $tipo['id']
                    ? 'Tipo existente preservado' : 'Tipo ja cadastrado diverge do Excel; revisar manualmente']);
        }
        // Tipo ja definido pelo operador nunca e sobrescrito. Uma loja marcada
        // Inativa continua Inativa. Cadastro Pendente com CXS passa a Ativa.
        $novaSituacao = $situacao === 'Inativa' ? 'Inativa' : ($caixas === null ? 'Pendente' : 'Ativa');
        return ['acao' => 'atribuir', 'motivo' => $caixas === null ? 'Faltam CXS para calcular offload' :
            ($situacao === 'Inativa' ? 'Loja inativa preservada' : 'Pronta para offload por CXS'),
            'tipo_id' => $tipo['id'], 'situacao' => $novaSituacao, 'pendente_cxs' => $caixas === null];
    }

    private function carregarEstado(bool $lock): array
    {
        // Sintaxe compartilhada por MySQL 5.7/8 e MariaDB; FOR SHARE exige MySQL 8.
        $sqlTipos = 'SELECT id, nome, ativo FROM tipos_loja_mbescala ORDER BY id' . ($lock ? ' LOCK IN SHARE MODE' : '');
        $tipos = [];
        foreach ($this->conn->query($sqlTipos)->fetchAll(PDO::FETCH_ASSOC) as $tipo) {
            $tipos[(string)$tipo['nome']] = ['id' => (int)$tipo['id'], 'ativo' => (int)$tipo['ativo'] === 1];
        }
        $stmt = $this->conn->prepare('SELECT DISTINCT sigla_loja FROM pegada_cache_mbescala WHERE sigla_cd = ?');
        $stmt->execute([$this->cd]);
        $cache = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $codigo) $cache[strtoupper((string)$codigo)] = true;

        $stmt = $this->conn->prepare('SELECT id, sigla_loja, tipo_loja_id, caixas_previstas,
                        situacao_cadastro, versao_registro FROM lojas_cadastro_mbescala
                    WHERE sigla_cd = ? ORDER BY sigla_loja' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$this->cd]);
        $cadastros = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cadastros[strtoupper((string)$c['sigla_loja'])] = [
                'id' => (int)$c['id'],
                'tipo_loja_id' => $c['tipo_loja_id'] === null ? null : (int)$c['tipo_loja_id'],
                'caixas_previstas' => $c['caixas_previstas'] === null ? null : (int)$c['caixas_previstas'],
                'situacao_cadastro' => (string)$c['situacao_cadastro'],
                'versao_registro' => (int)$c['versao_registro'],
            ];
        }
        return [$tipos, $cache, $cadastros];
    }

    private function montarPlano(array $linhas, array $tipos, array $cache, array $cadastros): array
    {
        $itens = [];
        $estado = [];
        $resumo = ['recebidas' => count($linhas), 'atribuidas' => 0, 'mantidas' => 0,
            'ignoradas' => 0, 'sem_cxs' => 0, 'ativadas' => 0];
        foreach ($linhas as $linha) {
            $codigo = $linha['sigla_loja'];
            $cad = $cadastros[$codigo] ?? null;
            $decisao = self::decidir($linha, isset($cache[$codigo]), $cad, $tipos);
            $resumo[$decisao['acao'] === 'atribuir' ? 'atribuidas' :
                ($decisao['acao'] === 'manter' ? 'mantidas' : 'ignoradas')]++;
            if ($decisao['acao'] === 'atribuir' && $decisao['pendente_cxs']) $resumo['sem_cxs']++;
            if ($decisao['acao'] === 'atribuir' && $decisao['situacao'] === 'Ativa' &&
                ($cad['situacao_cadastro'] ?? 'Pendente') !== 'Ativa') $resumo['ativadas']++;
            $itens[] = ['sigla_loja' => $codigo, 'tipo' => $linha['tipo_atual']] + $decisao;
            $estado[] = [$codigo, isset($cache[$codigo]), $cad];
        }
        $material = json_encode([$this->cd, $linhas, $estado, $tipos], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $token = hash_hmac('sha256', $material, $this->csrf);
        return ['status' => 'sucesso', 'resumo' => $resumo, 'itens' => $itens, 'token' => $token,
            'aviso' => 'Somente tipo e estado de cadastro de offload serao atualizados. Nenhuma rota ou escala sera alterada.'];
    }

    public function previa(array $entrada): array
    {
        $linhas = self::normalizarLinhas($entrada);
        [$tipos, $cache, $cadastros] = $this->carregarEstado(false);
        $plano = $this->montarPlano($linhas, $tipos, $cache, $cadastros);
        // Envia apenas um resumo ilustrativo; o plano completo permanece no servidor
        // e sera recalculado/assinado na confirmacao.
        $plano['amostras'] = array_slice(array_values(array_filter($plano['itens'],
            static fn($i) => $i['acao'] === 'atribuir')), 0, 15);
        unset($plano['itens']);
        return $plano;
    }

    public function aplicar(array $entrada, string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new InvalidArgumentException('Execute a previa de tipos antes de aplicar.');
        }
        $linhas = self::normalizarLinhas($entrada);
        $this->conn->beginTransaction();
        try {
            [$tipos, $cache, $cadastros] = $this->carregarEstado(true);
            $plano = $this->montarPlano($linhas, $tipos, $cache, $cadastros);
            if (!hash_equals($plano['token'], $token)) {
                throw new RuntimeException('Cadastro ou regras alterados desde a previa. Recarregue a planilha.');
            }
            $usuario = $this->conn->prepare('SELECT id FROM usuarios_mbescala WHERE username = ? LIMIT 1');
            $usuario->execute([$this->usuario]);
            $autor = $usuario->fetchColumn();
            $autor = $autor === false ? null : (int)$autor;
            $insert = $this->conn->prepare("INSERT INTO lojas_cadastro_mbescala
                (sigla_cd, sigla_loja, tipo_loja_id, caixas_previstas, situacao_cadastro,
                    fonte_tipo, versao_registro, alterado_por_id)
                VALUES (?, ?, ?, NULL, 'Pendente', 'Excel', 1, ?)");
            $update = $this->conn->prepare("UPDATE lojas_cadastro_mbescala
                  SET tipo_loja_id = ?, fonte_tipo = 'Excel', situacao_cadastro = ?,
                      versao_registro = versao_registro + 1, alterado_por_id = ?
                WHERE id = ? AND sigla_cd = ? AND versao_registro = ? AND tipo_loja_id IS NULL");
            foreach ($plano['itens'] as $item) {
                if ($item['acao'] !== 'atribuir') continue;
                $cad = $cadastros[$item['sigla_loja']] ?? null;
                if ($cad === null) {
                    $insert->execute([$this->cd, $item['sigla_loja'], $item['tipo_id'], $autor]);
                } else {
                    $update->execute([$item['tipo_id'], $item['situacao'], $autor,
                        $cad['id'], $this->cd, $cad['versao_registro']]);
                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('Loja ' . $item['sigla_loja'] . ' alterada durante a importacao.');
                    }
                }
            }
            $this->conn->commit();
            error_log('[MBEscala/OffloadTipos] tipos conciliados CD=' . $this->cd .
                ' alterados=' . $plano['resumo']['atribuidas']);
            return ['status' => 'sucesso', 'resumo' => $plano['resumo'],
                'msg' => 'Tipos conciliados. Offload atualizado onde ha CXS; nenhuma rota ou escala foi modificada.'];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            throw $e;
        }
    }
}
