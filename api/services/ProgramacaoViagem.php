<?php
declare(strict_types=1);

require_once __DIR__ . '/OcupacaoVeiculo.php';

/** A programação registrada determina a janela de uma alocação de recursos. */
final class ProgramacaoViagem
{
    private const HORAS = ['hora_saida','horario_saida','hora_saida_manual','hora_saida_snapshot'];
    private const DURACOES = ['duracao','duracao_manual','duracao_estimada_hs','duracao_snapshot_hs'];
    private const DEMANDA = ['dia_semana','paradas','paradas_json','lojas','sequencia_lojas','cxs','cxs_total',
        'total_cxs','offload','offload_minutos','tempo_descarga','programacao','snapshot_origem','snapshot_capturado_em'];

    public static function origem(array $viagem): string
    {
        if (isset($viagem['hora_saida_manual']) || isset($viagem['duracao_manual'])) return 'manual_legado';
        if (isset($viagem['hora_saida_snapshot'],$viagem['duracao_snapshot_hs'])) {
            return $viagem['snapshot_origem'] ?? 'snapshot_sem_origem';
        }
        return 'cadastro_sem_snapshot';
    }

    public static function hora(array $viagem): ?string
    {
        return self::normalizarHora($viagem['hora_saida_manual'] ?? $viagem['hora_saida_snapshot'] ?? $viagem['horario_saida'] ?? null);
    }

    public static function duracao(array $viagem): ?float
    {
        return self::normalizarDuracao($viagem['duracao_manual'] ?? $viagem['duracao_snapshot_hs'] ?? $viagem['duracao_estimada_hs'] ?? null);
    }

    /** Campos enviados por clientes legados podem ecoar o plano, sem persistir overrides. */
    public static function rejeicao(array $pedido, array $viagem, string $cd): ?array
    {
        $hora = self::hora($viagem);
        $duracao = self::duracao($viagem);
        foreach ($pedido as $chave => $valor) {
            $campo = strtolower((string)$chave);
            if (in_array($campo, self::DEMANDA, true)) {
                return self::divergencia($campo);
            }
            if ($valor === null) continue;
            $diverge = match (true) {
                in_array($campo, self::HORAS, true) => $hora === null || self::normalizarHora($valor) !== $hora,
                in_array($campo, self::DURACOES, true) => $duracao === null || self::normalizarDuracao($valor) !== $duracao,
                in_array($campo, ['data','data_escala','data_partida'], true) => $valor !== $viagem['data_escala'],
                in_array($campo, ['id_rota','rota','rota_id'], true) => !is_scalar($valor) || (string)$valor !== (string)$viagem['id_rota'],
                in_array($campo, ['sigla_cd','cd'], true) => $valor !== $cd,
                default => false,
            };
            if ($diverge) return self::divergencia($campo);
        }
        if ($hora === null || $duracao === null) {
            return ['status'=>'erro','codigo'=>'PROGRAMACAO_INSUFICIENTE','msg'=>'A viagem precisa de partida e duração registradas. Confira a programação da rota.'];
        }
        return null;
    }

    public static function divergencia(string $campo): array
    {
        return ['status'=>'erro','codigo'=>'PROGRAMACAO_IMUTAVEL','campo'=>$campo,
            'msg'=>"A programação da rota é fixa. O campo {$campo} diverge ou pertence à malha. Altere somente recursos."];
    }

    /** Comandos que não recebem uma viagem editável tampouco recebem campos de malha. */
    public static function campoReservado(array $pedido): ?string
    {
        foreach (array_keys($pedido) as $chave) {
            $campo = strtolower((string)$chave);
            if (in_array($campo, self::HORAS, true) || in_array($campo, self::DURACOES, true)
                || in_array($campo, self::DEMANDA, true)
                || in_array($campo, ['id_rota','rota','rota_id','data_escala','data_partida'], true)) {
                return $campo;
            }
        }
        return null;
    }

    public static function janelaVeiculo(array $viagem, int $carregamento, int $setup): array
    {
        $hora = self::hora($viagem);
        $duracao = self::duracao($viagem);
        if ($hora === null || $duracao === null) {
            throw new InvalidArgumentException('A viagem precisa de programação suficiente para calcular a ocupação.');
        }
        $dia = $viagem['data_escala'];
        return [
            'origem'=>self::origem($viagem),
            'partida_prevista'=>OcupacaoVeiculo::dataHora($dia . ' ' . $hora),
            'duracao_prevista_hs'=>$duracao,
            'planejada'=>OcupacaoVeiculo::intervalo($dia,$hora,$duracao,0,$carregamento,$setup),
            'operacional'=>OcupacaoVeiculo::intervalo($dia,$hora,$duracao,
                (int)($viagem['atraso_minutos'] ?? 0) + (int)($viagem['ajuste_total_min'] ?? 0),$carregamento,$setup),
        ];
    }

    private static function normalizarHora(mixed $hora): ?string
    {
        if (!is_string($hora) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$hora)) return null;
        return strlen($hora) === 5 ? $hora . ':00' : $hora;
    }

    private static function normalizarDuracao(mixed $duracao): ?float
    {
        if (!is_numeric($duracao)) return null;
        $horas = (float)$duracao;
        return is_finite($horas) && $horas > 0 && $horas <= 999.99 ? $horas : null;
    }
}
