<?php
require_once __DIR__ . '/../services/RegimeEscalaRepositorio.php';
/**
 * ConfiguracaoController.php
 * Controlador para gerenciar as regras de negócio dinâmicas por CD.
 */
class ConfiguracaoController {
    private $conn;
    private $sigla_cd;
    private $perfil;

    public function __construct($sigla_cd, $perfil) {
        $this->conn = (new Database())->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil = $perfil;
    }

    public function processRequest($action) {
        $methods = ['obter' => 'GET', 'salvar' => 'POST', 'regime_previa' => 'POST', 'regime_publicar' => 'POST'];
        if (isset($methods[$action]) && ($_SERVER['REQUEST_METHOD'] ?? '') !== $methods[$action]) {
            http_response_code(405);
            header('Allow: ' . $methods[$action]);
            echo json_encode(['status' => 'erro', 'msg' => 'Método não permitido.']);
            return;
        }
        switch ($action) {
            case 'obter':
                $this->obter();
                break;
            case 'salvar':
                $this->salvar();
                break;
            case 'regime_previa':
            case 'regime_publicar':
                $this->regime($action === 'regime_publicar');
                break;
            default:
                http_response_code(404);
                echo json_encode(['status' => 'erro', 'msg' => 'Ação não encontrada']);
                break;
        }
    }

    private function obter() {
        $stmt = $this->conn->prepare("SELECT * FROM configuracoes_cd_mbescala WHERE sigla_cd = ? LIMIT 1");
        $stmt->execute([$this->sigla_cd]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            // Retorna defaults se não existe no banco
            $row = [
                'sigla_cd' => $this->sigla_cd,
                'origem_endereco' => null,
                'origem_lat' => null,
                'origem_lon' => null,
                'origem_atualizada_at' => null,
                'folgas_por_semana' => 1,
                'folga_domingo_garantida' => 1,
                'max_domingos_trabalhados_mes' => 3,
                'reserva_domingo' => 2,
                'reserva_segunda' => 2,
                'reserva_terca' => 2,
                'reserva_quarta' => 2,
                'reserva_quinta' => 2,
                'reserva_sexta' => 2,
                'reserva_sabado' => 2
            ];
        }

        // Converte valores numéricos para o tipo correto no JSON
        $row['origem_lat'] = $row['origem_lat'] === null ? null : (float) $row['origem_lat'];
        $row['origem_lon'] = $row['origem_lon'] === null ? null : (float) $row['origem_lon'];
        $row['folgas_por_semana'] = intval($row['folgas_por_semana']);
        $row['folga_domingo_garantida'] = intval($row['folga_domingo_garantida']);
        $row['max_domingos_trabalhados_mes'] = intval($row['max_domingos_trabalhados_mes']);
        $row['reserva_domingo'] = intval($row['reserva_domingo']);
        $row['reserva_segunda'] = intval($row['reserva_segunda']);
        $row['reserva_terca'] = intval($row['reserva_terca']);
        $row['reserva_quarta'] = intval($row['reserva_quarta']);
        $row['reserva_quinta'] = intval($row['reserva_quinta']);
        $row['reserva_sexta'] = intval($row['reserva_sexta']);
        $row['reserva_sabado'] = intval($row['reserva_sabado']);

        $vigencias = (new RegimeEscalaRepositorio($this->conn, $this->sigla_cd))->vigencias();
        echo json_encode(['status' => 'sucesso', 'config' => $row, 'regimes' => $vigencias,
            'regime_data_referencia' => (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d')]);
    }

    private function regime(bool $publicar): void {
        if ($this->perfil !== 'admin') {
            http_response_code(403);
            echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado às mudanças de regime.']);
            return;
        }
        $dados = json_decode(file_get_contents('php://input'), true);
        if (!is_array($dados)) {
            http_response_code(400);
            echo json_encode(['status' => 'erro', 'msg' => 'Envie um objeto JSON válido.']);
            return;
        }
        if (($dados['sigla_cd'] ?? null) !== $this->sigla_cd) {
            http_response_code(403);
            echo json_encode(['status' => 'erro', 'msg' => 'A prévia deve se referir ao CD ativo.']);
            return;
        }
        try {
            $repositorio = new RegimeEscalaRepositorio($this->conn, $this->sigla_cd);
            $resultado = $publicar ? $repositorio->publicar($dados, (int) ($_SESSION['user_id'] ?? 0))
                : $repositorio->previsualizar($dados);
            echo json_encode(['status' => 'sucesso', 'resultado' => $resultado]);
        } catch (InvalidArgumentException $erro) {
            http_response_code(422);
            echo json_encode(['status' => 'erro', 'msg' => $erro->getMessage()]);
        } catch (DomainException $erro) {
            http_response_code(409);
            echo json_encode(['status' => 'erro', 'msg' => $erro->getMessage()]);
        } catch (PDOException $erro) {
            if ($erro->getCode() !== '42S02') throw $erro;
            http_response_code(409);
            echo json_encode(['status' => 'erro', 'msg' => 'Estrutura de jornada ou treinamento pendente de instalação.']);
        }
    }

    private static function normalizarOrigem($endereco, $lat, $lon): array {
        return [
            'endereco' => $endereco === null ? null : trim((string) $endereco),
            'lat' => $lat === null || $lat === '' || !is_numeric($lat) ? null : (float) $lat,
            'lon' => $lon === null || $lon === '' || !is_numeric($lon) ? null : (float) $lon,
        ];
    }

    private static function origemDiferente(?array $anterior, array $atual): bool {
        $anterior = self::normalizarOrigem(
            $anterior['origem_endereco'] ?? null,
            $anterior['origem_lat'] ?? null,
            $anterior['origem_lon'] ?? null
        );

        return $anterior !== $atual;
    }

    private function salvar() {
        if ($this->perfil !== 'admin') {
            http_response_code(403);
            echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado. Apenas administradores podem alterar as regras do CD.']);
            return;
        }

        $data = json_decode(file_get_contents("php://input"), true);

        if (!is_array($data)) {
            http_response_code(400);
            echo json_encode(['status' => 'erro', 'msg' => 'Envie um objeto JSON válido.']);
            return;
        }

        if (!isset($data['folga_domingo_garantida']) ||
            !isset($data['max_domingos_trabalhados_mes'])) {
            http_response_code(400);
            echo json_encode(['status' => 'erro', 'msg' => 'Dados incompletos.']);
            return;
        }

        $bounds = ['folgas_por_semana' => [1, 2], 'folga_domingo_garantida' => [0, 1],
            'max_domingos_trabalhados_mes' => [0, 5]];
        foreach (['domingo','segunda','terca','quarta','quinta','sexta','sabado'] as $dia) {
            $bounds['reserva_' . $dia] = [0, 2147483647];
        }
        foreach ($bounds as $field => [$min, $max]) {
            if (!array_key_exists($field, $data)) continue;
            $value = $data[$field];
            if ((!is_int($value) && !(is_string($value) && preg_match('/^\d+$/D', $value)))
                || $value < $min || $value > $max) {
                http_response_code(422);
                echo json_encode(['status' => 'erro', 'msg' => "{$field} deve ser inteiro entre {$min} e {$max}."]);
                return;
            }
        }

        $origemInformada = array_key_exists('origem_endereco', $data)
            || array_key_exists('origem_lat', $data)
            || array_key_exists('origem_lon', $data);

        $oldStmt = $this->conn->prepare('SELECT origem_endereco, origem_lat, origem_lon, origem_atualizada_at, folgas_por_semana FROM configuracoes_cd_mbescala WHERE sigla_cd = ? LIMIT 1');
        $oldStmt->execute([$this->sigla_cd]);
        $old = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Clientes antigos podem enviar o valor legado, mas não podem reescrever o passado.
        if (array_key_exists('folgas_por_semana', $data) && (int)$data['folgas_por_semana'] !== (int)($old['folgas_por_semana'] ?? 1)) {
            http_response_code(409);
            echo json_encode(['status'=>'erro', 'msg'=>'Altere o regime somente pela nova vigência. O calendário anterior deve ser preservado.']);
            return;
        }

        $origemAnterior = self::normalizarOrigem(
            $old['origem_endereco'] ?? null,
            $old['origem_lat'] ?? null,
            $old['origem_lon'] ?? null
        );
        $origemAtual = $origemInformada
            ? self::normalizarOrigem(
                $data['origem_endereco'] ?? null,
                $data['origem_lat'] ?? null,
                $data['origem_lon'] ?? null
            )
            : $origemAnterior;
        $origemCompleta = $origemAtual['endereco'] !== null && $origemAtual['endereco'] !== ''
            && $origemAtual['lat'] !== null && $origemAtual['lon'] !== null;

        if ($origemInformada) {
            $latRaw = $data['origem_lat'] ?? null;
            $lonRaw = $data['origem_lon'] ?? null;
            $latInvalida = $latRaw !== null && $latRaw !== '' && !is_numeric($latRaw);
            $lonInvalida = $lonRaw !== null && $lonRaw !== '' && !is_numeric($lonRaw);
            if ($latInvalida || $lonInvalida || ($origemAtual['lat'] !== null && ($origemAtual['lat'] < -90 || $origemAtual['lat'] > 90)) || ($origemAtual['lon'] !== null && ($origemAtual['lon'] < -180 || $origemAtual['lon'] > 180)) || ($origemAtual['endereco'] !== null && strlen($origemAtual['endereco']) > 300)) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'code' => 'ORIGEM_INVALIDA', 'msg' => 'Latitude deve estar entre -90 e 90, longitude entre -180 e 180 e endereço até 300 caracteres.']);
                return;
            }
        }

        $origemMudou = $origemInformada && self::origemDiferente($old, $origemAtual);
        $origemAtualizadaAt = $origemMudou
            ? ($origemCompleta ? date('Y-m-d H:i:s') : null)
            : ($old['origem_atualizada_at'] ?? null);

        $stmt = $this->conn->prepare("
            INSERT INTO configuracoes_cd_mbescala (
                sigla_cd, origem_endereco, origem_lat, origem_lon, origem_atualizada_at,
                folga_domingo_garantida, max_domingos_trabalhados_mes,
                reserva_domingo, reserva_segunda, reserva_terca, reserva_quarta, reserva_quinta, reserva_sexta, reserva_sabado
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                origem_endereco = VALUES(origem_endereco),
                origem_lat = VALUES(origem_lat),
                origem_lon = VALUES(origem_lon),
                origem_atualizada_at = VALUES(origem_atualizada_at),
                folga_domingo_garantida = VALUES(folga_domingo_garantida),
                max_domingos_trabalhados_mes = VALUES(max_domingos_trabalhados_mes),
                reserva_domingo = VALUES(reserva_domingo),
                reserva_segunda = VALUES(reserva_segunda),
                reserva_terca = VALUES(reserva_terca),
                reserva_quarta = VALUES(reserva_quarta),
                reserva_quinta = VALUES(reserva_quinta),
                reserva_sexta = VALUES(reserva_sexta),
                reserva_sabado = VALUES(reserva_sabado)
        ");

        $success = $stmt->execute([
            $this->sigla_cd,
            $origemAtual['endereco'],
            $origemAtual['lat'],
            $origemAtual['lon'],
            $origemAtualizadaAt,
            intval($data['folga_domingo_garantida']),
            intval($data['max_domingos_trabalhados_mes']),
            intval($data['reserva_domingo'] ?? 2),
            intval($data['reserva_segunda'] ?? 2),
            intval($data['reserva_terca'] ?? 2),
            intval($data['reserva_quarta'] ?? 2),
            intval($data['reserva_quinta'] ?? 2),
            intval($data['reserva_sexta'] ?? 2),
            intval($data['reserva_sabado'] ?? 2)
        ]);

        if ($success) {
            // KM e tempos historicos sao cadastrais: mudar origem nao apaga o cache.
            // A revisao das distancias apos mudar a origem sera feita manualmente.
            echo json_encode(['status' => 'sucesso', 'msg' => $origemMudou
                ? 'Origem do CD salva. Os KM e tempos existentes foram preservados; revise-os se a origem operacional mudou.'
                : 'Regras de negócio salvas com sucesso!']);
        } else {
            http_response_code(500);
            echo json_encode(['status' => 'erro', 'msg' => 'Erro ao salvar as configurações.']);
        }
    }
}
?>
