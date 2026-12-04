<?php
declare(strict_types=1);

/** Avalia somente os intervalos descritos na sequência de uma viagem. */
final class JornadaPernoite
{
    public const REPOUSO_NAO_COMPROVADO = 'REPOUSO_NAO_COMPROVADO';
    public const MENSAGEM_REPOUSO = 'Pernoite com repouso não comprovado. Registre e revise os segmentos do planejamento da viagem.';
    private const FUSO_OPERACIONAL = 'America/Sao_Paulo';
    private const INTERJORNADA_SEGUNDOS = 11 * 3600 + 60;
    public const JORNADA_SEGUNDOS = 11 * 3600 + 20 * 60;
    private const TIPOS = ['direcao', 'trabalho', 'espera', 'setup', 'deslocamento', 'pausa', 'descanso'];
    private const ORIGENS = [
        'planejamento' => ['programacao'],
        'execucao' => ['declaracao', 'medicao', 'registro_confirmado'],
    ];

    /** Virar o dia civil não reinicia a jornada. Pernoite explícito ou duração
     * superior ao limite operacional exige evidência de repouso interno. */
    public static function exigePlano(string $dia, ?string $hora, ?float $duracao, bool $marcada): bool
    {
        if ($marcada) return true;
        if ($duracao === null || !is_finite($duracao) || $duracao <= 0) return false;
        return (int) round($duracao * 3600) > self::JORNADA_SEGUNDOS;
    }

    public static function partidaOperacional(string $dia, string $hora): ?DateTimeImmutable
    {
        $instante = $dia . ' ' . $hora;
        $partida = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $instante, new DateTimeZone(self::FUSO_OPERACIONAL));
        return $partida && $partida->format('Y-m-d H:i:s') === $instante ? $partida : null;
    }

    public static function normalizar(string $natureza, string $fuso, array $segmentos): array
    {
        $zona = self::fuso($fuso);
        if (!isset(self::ORIGENS[$natureza]) || !array_is_list($segmentos) || count($segmentos) > 200) {
            throw new InvalidArgumentException('Informe o tipo de jornada e até 200 segmentos ordenados.');
        }

        $normalizados = [];
        $fimAnterior = null;
        $primeiroInicio = null;
        foreach ($segmentos as $segmento) {
            if (!is_array($segmento) || !in_array($segmento['tipo'] ?? null, self::TIPOS, true) ||
                !in_array($segmento['origem'] ?? null, self::ORIGENS[$natureza], true)) {
                throw new InvalidArgumentException('Tipo ou origem de segmento incompatível com a jornada.');
            }
            $inicio = self::instante($segmento['inicio'] ?? null, $zona);
            $fim = self::instante($segmento['fim'] ?? null, $zona);
            if ($inicio >= $fim || ($fimAnterior !== null && $inicio < $fimAnterior)) {
                throw new InvalidArgumentException('Os segmentos devem ter duração positiva, sem sobreposição e em ordem cronológica.');
            }
            $primeiroInicio ??= $inicio;
            if ($fim->getTimestamp() - $primeiroInicio->getTimestamp() > 60 * 86400) {
                throw new InvalidArgumentException('A sequência deve abranger até 60 dias.');
            }
            $normalizados[] = [
                'tipo' => $segmento['tipo'],
                'origem' => $segmento['origem'],
                'referencia' => self::texto($segmento['referencia'] ?? null, 'a referência da fonte'),
                'inicio' => $inicio->format(DateTimeInterface::ATOM),
                'fim' => $fim->format(DateTimeInterface::ATOM),
            ];
            $fimAnterior = $fim;
        }

        return $normalizados;
    }

    public static function texto(mixed $valor, string $campo): string
    {
        if (!is_string($valor) || !preg_match('/\A[^\p{C}]{1,200}\z/u', trim($valor))) {
            throw new InvalidArgumentException('Informe ' . $campo . ' em até 200 caracteres.');
        }
        return trim($valor);
    }

    public static function avaliar(string $natureza, string $estado, string $fuso, array $segmentos): array
    {
        $zona = self::fuso($fuso);
        $dias = [];
        $maiorJornada = $repouso = $maiorRepouso = $lacunas = 0;
        $inicioJornada = null;
        $fimAnterior = null;
        $declarado = false;
        foreach ($segmentos as $segmento) {
            $inicio = new DateTimeImmutable($segmento['inicio']);
            $fim = new DateTimeImmutable($segmento['fim']);
            $duracao = $fim->getTimestamp() - $inicio->getTimestamp();
            if ($fimAnterior !== null && $inicio > $fimAnterior) {
                $lacunas++;
                $repouso = 0;
                // A lacuna não prova descanso nem trabalho contínuo.
                $inicioJornada = null;
            }
            $fimAnterior = $fim;
            $declarado = $declarado || $segmento['origem'] === 'declaracao';
            if ($segmento['tipo'] === 'descanso') {
                $repouso += $duracao;
                $maiorRepouso = max($maiorRepouso, $repouso);
                continue;
            }
            if ($repouso >= self::INTERJORNADA_SEGUNDOS) {
                $inicioJornada = null;
            }
            $repouso = 0;
            // Esperas e pausas inferiores à interjornada não iniciam nova jornada.
            $inicioJornada ??= $inicio;
            $maiorJornada = max($maiorJornada, $fim->getTimestamp() - $inicioJornada->getTimestamp());
            // Uma pausa não conta como trabalho nem comprova interjornada.
            if ($segmento['tipo'] === 'pausa') continue;

            $local = $inicio->setTimezone($zona);
            while ($local < $fim) {
                $proximaMeiaNoite = $local->modify('tomorrow')->setTime(0, 0);
                $limite = min($fim->getTimestamp(), $proximaMeiaNoite->getTimestamp());
                $dia = $local->format('Y-m-d');
                $dias[$dia] = ($dias[$dia] ?? 0) + $limite - $local->getTimestamp();
                $local = $proximaMeiaNoite;
            }
        }

        $motivos = [];
        if (!$dias) {
            $motivos[] = 'Sequência de trabalho da viagem não registrada.';
        }
        if (!$maiorRepouso) {
            $motivos[] = 'Repouso sem segmento explícito.';
        }
        if ($lacunas) {
            $motivos[] = 'Há lacunas sem atividade registrada.';
        }
        if ($natureza === 'execucao' && $declarado) {
            $motivos[] = 'Há trechos apenas declarados, aguardando medição ou registro confirmado.';
        }
        $estadoResultado = 'evidencia_pendente';
        if ($maiorJornada > self::JORNADA_SEGUNDOS || ($dias && max($dias) > self::JORNADA_SEGUNDOS)) {
            $estadoResultado = 'inconsistente';
            $motivos[] = 'O intervalo da jornada excede 11h20 sem repouso contínuo de 11h01, ou o trabalho supera 11h20 no mesmo dia.';
        } elseif (!$motivos && $estado !== 'aprovada') {
            $estadoResultado = 'revisao_pendente';
            $motivos[] = 'Sequência aguardando revisão administrativa.';
        } elseif (!$motivos) {
            $estadoResultado = 'limites_da_sequencia_revisados';
        }

        return [
            'estado' => $estadoResultado,
            'motivos' => $motivos,
            'lacunas' => $lacunas,
            'trabalho_por_dia_segundos' => $dias,
            'maior_jornada_segundos' => $maiorJornada,
            'maior_repouso_registrado_segundos' => $maiorRepouso,
        ];
    }

    private static function fuso(string $nome): DateTimeZone
    {
        if (!in_array($nome, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Informe um fuso IANA válido, como America/Sao_Paulo.');
        }
        return new DateTimeZone($nome);
    }

    private static function instante(mixed $valor, DateTimeZone $fuso): DateTimeImmutable
    {
        if (!is_string($valor) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\z/', $valor)) {
            throw new InvalidArgumentException('Informe data e hora com segundos e deslocamento UTC.');
        }
        $data = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $valor);
        if (!$data || $data->setTimezone($fuso)->format(DateTimeInterface::ATOM) !== $valor) {
            throw new InvalidArgumentException('Horário inválido ou deslocamento incompatível com o fuso escolhido.');
        }
        return $data;
    }
}

final class RepousoNaoComprovado extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct(JornadaPernoite::MENSAGEM_REPOUSO);
    }
}
