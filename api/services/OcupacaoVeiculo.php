<?php

require_once __DIR__ . '/ExecucaoTemporal.php';
require_once __DIR__ . '/AjusteOperacional.php';
require_once __DIR__ . '/ProgramacaoFrota.php';

/** Janela física local [início, fim), usada pela escala, manutenção e projeção da Frota. */
final class OcupacaoVeiculo
{
    public static function intervalo(
        string $data,
        string $hora,
        float $duracao,
        int $atraso,
        int $carregamento,
        int $setup
    ): array {
        $hora = strlen($hora) === 5 ? $hora . ':00' : $hora;
        $saida = self::dataHora($data . ' ' . $hora);
        if (!$saida || !is_finite($duracao) || $duracao < 0 || $duracao > 999.99) {
            throw new InvalidArgumentException('Data, hora ou duração da ocupação inválida.');
        }
        $inicio = $saida->modify(sprintf('-%d seconds', max(0, $carregamento) * 60));
        $segundos = (int)round($duracao * 3600) + (max(0, $atraso) + max(0, $setup)) * 60;
        $fim = $saida->modify(sprintf('+%d seconds', $segundos));
        if ($fim <= $inicio || (int)$inicio->format('Y') < 1000 || (int)$fim->format('Y') > 9999) {
            throw new InvalidArgumentException('Intervalo de ocupação inválido.');
        }
        return ['inicio' => $inicio, 'fim' => $fim];
    }

    public static function dataHora(mixed $valor): ?DateTimeImmutable
    {
        if (!is_string($valor)) return null;
        foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $formato) {
            $data = DateTimeImmutable::createFromFormat('!' . $formato, $valor, new DateTimeZone(ExecucaoTemporal::FUSO));
            if ($data && $data->format($formato) === $valor && (int)$data->format('Y') >= 1000) return $data;
        }
        return null;
    }

    /**
     * $frota = true: programação de VEÍCULOS (a definitiva diária tem prioridade, ver ProgramacaoFrota).
     * $frota = false (padrão): programação da viagem, a mesma da escala de motoristas.
     */
    public static function saidaSql(?PDO $db = null, bool $frota = false): string
    {
        $definitiva = $frota ? ProgramacaoFrota::horaSql($db) . ', ' : '';
        return "TIMESTAMP(e.data_escala, COALESCE({$definitiva}e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00'))";
    }

    public static function duracaoSql(?PDO $db = null, bool $frota = false): string
    {
        $definitiva = $frota ? ProgramacaoFrota::duracaoSql($db) . ', ' : '';
        return "COALESCE({$definitiva}e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0)";
    }

    /** Expressões com aliases e (escala), r (rota) e t (tipo de veículo). */
    public static function inicioSql(?PDO $db = null, bool $frota = false): string
    {
        $saida = self::saidaSql($db, $frota);
        return "DATE_SUB($saida, INTERVAL GREATEST(COALESCE(t.tempo_carregamento_minutos, 0), 0) MINUTE)";
    }

    public static function fimOperacionalSql(?PDO $db = null, bool $frota = false): string
    {
        $saida = self::saidaSql($db, $frota);
        $duracao = self::duracaoSql($db, $frota);
        $base = $baseOriginal = "DATE_ADD($saida, INTERVAL ROUND(GREATEST($duracao, 0) * 3600) SECOND)";
        $precaucaoLegada = "CAST(DATE_ADD($base, INTERVAL GREATEST(COALESCE(e.atraso_minutos, 0), 0) MINUTE) AS DATETIME)";
        // Ajustes operacionais (carregamento, saída e viagem) deslocam o retorno.
        $ajuste = AjusteOperacional::retornoSql($db);
        if ($ajuste !== '0') {
            $base = "DATE_ADD($base, INTERVAL $ajuste MINUTE)";
            $precaucaoLegada = "CAST(DATE_ADD($base, INTERVAL GREATEST(COALESCE(e.atraso_minutos, 0), 0) MINUTE) AS DATETIME)";
        }
        if ($db === null || !ExecucaoTemporal::disponivel($db)) return $precaucaoLegada;

        // Apenas projeção operacional, nunca prova de execução ou de repouso.
        $projecao = "(SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(et.dados,'$.fim_operacional_local')) AS DATETIME)
            FROM execucao_temporal_eventos_mbescala et
            WHERE et.sigla_cd=r.sigla_cd AND et.id_escala=e.id
              AND JSON_UNQUOTE(JSON_EXTRACT(et.dados,'$.aplicado'))='true'
              AND CAST(JSON_UNQUOTE(JSON_EXTRACT(et.dados,'$.programacao.fim')) AS DATETIME)=$baseOriginal
            ORDER BY et.id DESC LIMIT 1)";
        return "CAST(GREATEST($base, COALESCE($projecao,$precaucaoLegada)) AS DATETIME)";
    }

    public static function fimSql(?PDO $db = null, bool $frota = false): string
    {
        $fim = self::fimOperacionalSql($db, $frota);
        $ajuste = AjusteOperacional::setupSql($db);
        $setup = "GREATEST(COALESCE(t.tempo_setup_minutos, 0), 0)" . ($ajuste === '0' ? '' : " + $ajuste");
        return "DATE_ADD(($fim), INTERVAL $setup MINUTE)";
    }
}
