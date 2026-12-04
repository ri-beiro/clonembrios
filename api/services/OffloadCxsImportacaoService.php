<?php
declare(strict_types=1);

/**
 * TASK 007 - Importacao separada da coluna CXS para o cadastro central de lojas.
 * Mantem tipo, distancia, tempo de deslocamento, rotas e escalas inalterados.
 * O offload nao e salvo como valor fixo: e recalculado sob consulta usando
 * lojas_cadastro_mbescala.caixas_previstas e a regra vigente do tipo.
 */
final class OffloadCxsImportacaoService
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

    /** @return array<int,array{sigla_loja:string,caixas_previstas:int}> */
    public static function normalizarLinhas(array $linhas): array
    {
        if (!$linhas || count($linhas) > 2500 || !array_is_list($linhas)) {
            throw new InvalidArgumentException('Importe de 1 a 2500 lojas por arquivo.');
        }
        $porLoja = [];
        foreach ($linhas as $linha) {
            if (!is_array($linha)) throw new InvalidArgumentException('Linha CXS invalida.');
            $sigla = strtoupper(trim((string)($linha['sigla_loja'] ?? '')));
            if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/D', $sigla)) {
                throw new InvalidArgumentException('Codigo da loja invalido na planilha CXS.');
            }
            $bruto = $linha['cxs'] ?? $linha['caixas_previstas'] ?? null;
            if (is_int($bruto)) $valor = (string)$bruto;
            elseif (is_string($bruto)) $valor = trim($bruto);
            else throw new InvalidArgumentException('CXS deve ser inteiro na loja ' . $sigla . '.');
            if (!preg_match('/^(?:0|[1-9][0-9]{0,6})$/D', $valor) || (int)$valor > 1000000) {
                throw new InvalidArgumentException('CXS invalido na loja ' . $sigla . ': informe inteiro de 0 a 1000000.');
            }
            $cxs = (int)$valor;
            if (isset($porLoja[$sigla]) && $porLoja[$sigla] !== $cxs) {
                throw new InvalidArgumentException('A loja ' . $sigla . ' tem CXS diferentes na mesma planilha. Revise antes de importar.');
            }
            $porLoja[$sigla] = $cxs;
        }
        ksort($porLoja, SORT_STRING);
        $resultado = [];
        foreach ($porLoja as $sigla => $cxs) {
            $resultado[] = ['sigla_loja' => $sigla, 'caixas_previstas' => $cxs];
        }
        return $resultado;
    }

    private function carregarEstado(bool $travar): array
    {
        $stmt = $this->conn->prepare('SELECT DISTINCT sigla_loja FROM pegada_cache_MBEscala WHERE sigla_cd = ?');
        $stmt->execute([$this->cd]);
        $existentes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sigla) {
            $existentes[strtoupper((string)$sigla)] = true;
        }
        $stmt = $this->conn->prepare(
            'SELECT l.id, l.sigla_loja, l.tipo_loja_id, l.caixas_previstas, l.situacao_cadastro, l.versao_registro
               FROM lojas_cadastro_mbescala l WHERE l.sigla_cd = ? ORDER BY l.sigla_loja'
            . ($travar ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$this->cd]);
        $cadastros = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $loja) {
            $cadastros[strtoupper((string)$loja['sigla_loja'])] = [
                'id' => (int)$loja['id'],
                'tipo_loja_id' => $loja['tipo_loja_id'] === null ? null : (int)$loja['tipo_loja_id'],
                'caixas_previstas' => $loja['caixas_previstas'] === null ? null : (int)$loja['caixas_previstas'],
                'situacao_cadastro' => (string)$loja['situacao_cadastro'],
                'versao_registro' => (int)$loja['versao_registro'],
            ];
        }
        return [$existentes, $cadastros];
    }

    private function montarPlano(array $linhas, array $existentes, array $cadastros): array
    {
        $itens = [];
        $resumo = ['recebidas' => count($linhas), 'novas' => 0, 'alteradas' => 0,
            'inalteradas' => 0, 'pendentes_tipo' => 0];
        $assinaturaEstado = [];
        foreach ($linhas as $linha) {
            $sigla = $linha['sigla_loja'];
            if (!isset($existentes[$sigla])) {
                throw new InvalidArgumentException('Loja ' . $sigla . ' nao existe no cadastro deste CD. Cadastre-a na malha antes.');
            }
            $atual = $cadastros[$sigla] ?? null;
            $novo = $linha['caixas_previstas'];
            $anterior = $atual['caixas_previstas'] ?? null;
            $acao = $atual === null ? 'nova' : ($anterior === $novo ? 'inalterada' : 'alterada');
            $resumo[$acao === 'nova' ? 'novas' : ($acao === 'alterada' ? 'alteradas' : 'inalteradas')]++;
            if (($atual['tipo_loja_id'] ?? null) === null) $resumo['pendentes_tipo']++;
            $assinaturaEstado[] = [$sigla, $atual];
            $itens[] = [
                'sigla_loja' => $sigla, 'cxs_anterior' => $anterior, 'cxs_nova' => $novo,
                'acao' => $acao, 'tipo_pendente' => ($atual['tipo_loja_id'] ?? null) === null,
            ];
        }
        $material = json_encode([$this->cd, $linhas, $assinaturaEstado], JSON_UNESCAPED_UNICODE);
        if ($material === false) throw new RuntimeException('Falha na assinatura da conferencia de CXS.');
        $token = hash_hmac('sha256', $material, $this->csrf);
        return ['status' => 'sucesso', 'resumo' => $resumo, 'itens' => $itens, 'token' => $token,
            'aviso' => 'Somente CXS sera alterado. Tipos ausentes permanecem pendentes. Nenhuma rota ou escala sera recalculada.'];
    }

    public function previa(array $entrada): array
    {
        $linhas = self::normalizarLinhas($entrada);
        [$existentes, $cadastros] = $this->carregarEstado(false);
        return $this->montarPlano($linhas, $existentes, $cadastros);
    }

    public function aplicar(array $entrada, string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new InvalidArgumentException('Previa CXS ausente. Confirme a conferencia antes de importar.');
        }
        $linhas = self::normalizarLinhas($entrada);
        $this->conn->beginTransaction();
        try {
            [$existentes, $cadastros] = $this->carregarEstado(true);
            $plano = $this->montarPlano($linhas, $existentes, $cadastros);
            if (!hash_equals($plano['token'], $token)) {
                throw new RuntimeException('Cadastro de lojas modificado desde a previa. Atualize antes de salvar CXS.');
            }
            $stmtUsr = $this->conn->prepare('SELECT id FROM usuarios_MBEscala WHERE username = ? LIMIT 1');
            $stmtUsr->execute([$this->usuario]);
            $idUsuario = $stmtUsr->fetchColumn();
            $idUsuario = $idUsuario === false ? null : (int)$idUsuario;
            $inserir = $this->conn->prepare(
                "INSERT INTO lojas_cadastro_mbescala
                 (sigla_cd, sigla_loja, caixas_previstas, situacao_cadastro, fonte_tipo, versao_registro, alterado_por_id)
                 VALUES (?, ?, ?, 'Pendente', 'Nao_classificado', 1, ?)"
            );
            $atualizar = $this->conn->prepare(
                "UPDATE lojas_cadastro_mbescala SET caixas_previstas = ?,
                    situacao_cadastro = CASE
                        WHEN situacao_cadastro = 'Pendente' AND tipo_loja_id IS NOT NULL THEN 'Ativa'
                        ELSE situacao_cadastro END,
                    versao_registro = versao_registro + 1,
                    alterado_por_id = ? WHERE id = ? AND sigla_cd = ? AND versao_registro = ?"
            );
            foreach ($plano['itens'] as $item) {
                if ($item['acao'] === 'inalterada') continue;
                $sigla = $item['sigla_loja'];
                $atual = $cadastros[$sigla] ?? null;
                if ($atual === null) {
                    $inserir->execute([$this->cd, $sigla, $item['cxs_nova'], $idUsuario]);
                } else {
                    $atualizar->execute([$item['cxs_nova'], $idUsuario, $atual['id'], $this->cd, $atual['versao_registro']]);
                    if ($atualizar->rowCount() !== 1) {
                        throw new RuntimeException('Cadastro da loja ' . $sigla . ' mudou durante a importacao.');
                    }
                }
            }
            $this->conn->commit();
            return ['status' => 'sucesso', 'resumo' => $plano['resumo'],
                'msg' => 'CXS importadas. Offload passa a usar esses valores; rotas e escalas nao foram alteradas.'];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            throw $e;
        }
    }
}
