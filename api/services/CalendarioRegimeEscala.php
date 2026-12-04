<?php
declare(strict_types=1);

final class CalendarioRegimeEscala
{
    private const DIAS = [
        'Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira',
        'Quinta-feira', 'Sexta-feira', 'Sabado',
    ];
    public const POLITICAS = ['6x1_fixa', '6x1_d06', '5x2_consecutiva', '5x2_fixa_rotativa', '5x2_rotativa'];

    public static function dataCivil($valor): ?DateTimeImmutable
    {
        if (!is_string($valor) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $valor)) return null;
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $valor, new DateTimeZone('UTC'));
        return $data && $data->format('Y-m-d') === $valor ? $data : null;
    }

    private static function semanas(DateTimeImmutable $origem, DateTimeImmutable $data): int
    {
        return (int) floor((int) $origem->diff($data)->format('%r%a') / 7);
    }

    private static function modulo(int $numero, int $divisor): int
    {
        return (($numero % $divisor) + $divisor) % $divisor;
    }

    public static function diaD06($diaInicial, $refData, $dataAlvo): ?string
    {
        $dia = array_search($diaInicial, self::DIAS, true);
        $data = self::dataCivil($dataAlvo);
        if ($dia === false || $data === null) return null;
        if ($refData === null || $refData === '') return $diaInicial;
        $ancora = self::dataCivil($refData);
        if ($ancora === null) return null;
        return self::DIAS[self::modulo($dia + self::semanas($ancora, $data), 7)];
    }

    /** Folgas civis planejadas. Mede-se o repouso efetivo separadamente. */
    public static function assinatura(array $motorista, ?array $regime, ?int $folgasLegado): string
    {
        $dados=[$motorista['dia_folga_semanal'] ?? null, $motorista['folga_ref_data'] ?? null,
            $regime['politica'] ?? null, $regime['ancora_cd'] ?? null, $regime['vigente_desde'] ?? null, $folgasLegado];
        // Assinaturas legadas permanecem byte a byte idênticas.
        if(($regime['politica']??null)==='5x2_fixa_rotativa' && (int)($regime['calendario_versao']??1)===2)$dados[]=['calendario_versao'=>2,'id'=>(int)($motorista['id']??0)];
        return hash('sha256', json_encode($dados, JSON_THROW_ON_ERROR));
    }

    public static function estado(array $motorista, string $dataAlvo, ?array $regime, ?int $folgasLegado): string
    {
        $base = self::estadoBase($motorista, $dataAlvo, $regime, $folgasLegado);
        $mov = $motorista['folgas_planejadas'][$dataAlvo] ?? null;
        if (!$mov || $base === 'dados_insuficientes') return $base;
        // Nunca perder o descanso de destino por uma edição posterior do cadastro.
        if ($mov['estado'] === 'folga') return 'folga';
        // A liberação da origem só vale para o cadastro e regime que a autorizaram.
        if ($mov['estado'] === 'disponivel' && hash_equals((string)($mov['assinatura'] ?? ''), self::assinatura($motorista,$regime,$folgasLegado))) return 'disponivel';
        return $base;
    }

    public static function estadoBase(array $motorista, string $dataAlvo, ?array $regime, ?int $folgasLegado): string
    {
        $data = self::dataCivil($dataAlvo);
        if ($data === null) return 'dados_insuficientes';
        $dia = (int) $data->format('w');
        $diaInicial = $motorista['dia_folga_semanal'] ?? null;
        $refData = $motorista['folga_ref_data'] ?? null;

        if ($regime === null) {
            if (!in_array($folgasLegado, [1, 2], true)) return 'dados_insuficientes';
            $nome = self::diaD06($diaInicial, $refData, $dataAlvo);
            $indice = array_search($nome, self::DIAS, true);
            $folga = $indice !== false && ($dia === $indice || ($folgasLegado === 2 && $dia === ($indice + 1) % 7));
            return $folga ? 'folga' : 'disponivel';
        }

        $politica = $regime['politica'] ?? null;
        $inicioReferencia = self::dataCivil($regime['ancora_cd'] ?? null);
        $fixo = array_search($diaInicial, self::DIAS, true);
        // Duas folgas variáveis: coorte determinística por identidade do cadastro.
        // Nenhuma depende do dia fixo ou altera a interpretação das políticas anteriores.
        if ($politica === '5x2_rotativa') {
            $id = filter_var($motorista['id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0 || $inicioReferencia === null) return 'dados_insuficientes';
            $primeira = self::modulo(($id - 1) % 7 + self::semanas($inicioReferencia, $data), 7);
            return in_array($dia, [$primeira, ($primeira + 3) % 7], true) ? 'folga' : 'disponivel';
        }
        if (!in_array($politica, self::POLITICAS, true) || $fixo === false || $inicioReferencia === null) {
            return 'dados_insuficientes';
        }
        $diasDeFolga = [$fixo];
        if ($politica === '6x1_d06' || $politica === '5x2_fixa_rotativa') {
            $ancoraMotorista = self::dataCivil($refData);
            if ($ancoraMotorista === null) return 'dados_insuficientes';
            if ($politica === '6x1_d06') {
                $diasDeFolga = [self::modulo($fixo + self::semanas($ancoraMotorista, $data), 7)];
            } else {
                // A folga adicional percorre os seis dias distintos da folga fixa.
                $ciclo = self::semanas($inicioReferencia, $data);
                // A fase V2 distribui os cadastros em seis coortes, sem alterar o dia fixo.
                // Somente novas vigências explicitamente versionadas usam essa regra.
                $versao=(int)($regime['calendario_versao']??1);
                if($versao===2){
                    $id=filter_var($motorista['id']??null,FILTER_VALIDATE_INT);
                    if($id===false||$id<=0)return 'dados_insuficientes';
                    $fase=$ciclo+($id-1)%6;
                }elseif($versao===1){$fase=$ciclo+self::semanas($ancoraMotorista,$inicioReferencia);}
                else return 'dados_insuficientes';
                $diasDeFolga[] = ($fixo + 1 + self::modulo($fase, 6)) % 7;
            }
        } elseif ($politica === '5x2_consecutiva') {
            $diasDeFolga[] = ($fixo + 1) % 7;
        }
        return in_array($dia, $diasDeFolga, true) ? 'folga' : 'disponivel';
    }
}
