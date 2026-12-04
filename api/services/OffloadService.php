<?php
declare(strict_types=1);

/**
 * MBEscala - calculo deterministico de tempo de descarga.
 * TASK 002: componente isolado. Nenhuma consulta/gravacao no banco, nenhuma
 * chamada externa e nenhum efeito sobre duracoes de rotas existentes.
 *
 * Os nomes das chaves seguem regras_offload_mbescala.
 * Fonte: menu-lateral-e-offload.md, formula da secao 2.2.
 */
final class OffloadService
{
    /**
     * @param int $caixas Quantidade prevista (zero e valido).
     * @param array<string,mixed> $regra Regra de offload ativa.
     * @return array{minutos_variaveis:int,minutos_fixos:int,total_minutos:int}
     */
    public static function calcular(int $caixas, array $regra): array
    {
        if ($caixas < 0) {
            throw new InvalidArgumentException('Quantidade de caixas nao pode ser negativa.');
        }
        if (isset($regra['ativo']) && (int) $regra['ativo'] !== 1) {
            throw new InvalidArgumentException('Regra de offload inativa.');
        }

        $unidade = (string) ($regra['unidade'] ?? 'undefined');
        $fixos = self::numeroNaoNegativoInteiro($regra['minutos_fixos'] ?? 0, 'Minutos fixos');
        if ($fixos > 1440) {
            throw new InvalidArgumentException('Minutos fixos acima do limite permitido.');
        }

        switch ($unidade) {
            case 'boxes_per_hour':
                $taxa = self::decimalEscalado($regra['caixas_por_hora'] ?? null, 3, 'Caixas por hora');
                $minutosVariaveis = self::arredondarProduto($caixas, 60000, $taxa);
                break;
            case 'seconds_per_box':
                $taxa = self::decimalEscalado($regra['tempo_por_caixa'] ?? null, 4, 'Segundos por caixa');
                $minutosVariaveis = self::arredondarProduto($caixas, $taxa, 600000);
                break;
            case 'minutes_per_box':
                $taxa = self::decimalEscalado($regra['tempo_por_caixa'] ?? null, 4, 'Minutos por caixa');
                $minutosVariaveis = self::arredondarProduto($caixas, $taxa, 10000);
                break;
            default:
                throw new InvalidArgumentException('Unidade de offload nao confirmada.');
        }

        if ($minutosVariaveis > PHP_INT_MAX - $fixos) {
            throw new InvalidArgumentException('Resultado do offload fora do intervalo permitido.');
        }
        return [
            'minutos_variaveis' => $minutosVariaveis,
            'minutos_fixos' => $fixos,
            'total_minutos' => $minutosVariaveis + $fixos,
        ];
    }

    /** A precisao e a mesma das colunas DECIMAL(12,3) e DECIMAL(12,4). */
    private static function decimalEscalado($valor, int $casas, string $campo): int
    {
        $numero = self::numeroPositivo($valor, $campo);
        $fator = 10 ** $casas;
        if ($numero !== round($numero, $casas) || $numero > 999999999999 / $fator) {
            throw new InvalidArgumentException("{$campo} excede a precisao do cadastro.");
        }
        return (int)round($numero * $fator);
    }

    /**
     * Arredonda a*b/divisor para cima na meia unidade exata, sem epsilon.
     * Cada termo e mantido como quociente/resto. A adicao binaria evita
     * transbordo do produto intermediario mesmo quando o resultado cabe.
     */
    private static function arredondarProduto(int $a, int $b, int $divisor): int
    {
        $inteiro = 0;
        $resto = 0;
        $termoInteiro = intdiv($a, $divisor);
        $termoResto = $a % $divisor;
        while ($b > 0) {
            if ($b % 2 === 1) {
                if ($inteiro > PHP_INT_MAX - $termoInteiro) {
                    throw new InvalidArgumentException('Resultado do offload fora do intervalo permitido.');
                }
                $inteiro += $termoInteiro;
                if ($resto >= $divisor - $termoResto) {
                    if ($inteiro === PHP_INT_MAX) throw new InvalidArgumentException('Resultado do offload fora do intervalo permitido.');
                    $inteiro++;
                    $resto -= $divisor - $termoResto;
                } else {
                    $resto += $termoResto;
                }
            }
            $b = intdiv($b, 2);
            if ($b === 0) break;
            $vaiUm = $termoResto >= $divisor - $termoResto ? 1 : 0;
            $termoResto = $vaiUm ? $termoResto - ($divisor - $termoResto) : $termoResto + $termoResto;
            if ($termoInteiro > intdiv(PHP_INT_MAX - $vaiUm, 2)) {
                throw new InvalidArgumentException('Resultado do offload fora do intervalo permitido.');
            }
            $termoInteiro = $termoInteiro * 2 + $vaiUm;
        }
        if ($resto >= intdiv($divisor, 2) + $divisor % 2) {
            if ($inteiro === PHP_INT_MAX) throw new InvalidArgumentException('Resultado do offload fora do intervalo permitido.');
            $inteiro++;
        }
        return $inteiro;
    }

    /** @param mixed $valor */
    private static function numeroPositivo($valor, string $campo): float
    {
        if (!is_int($valor) && !is_float($valor) && !(is_string($valor) && is_numeric($valor))) {
            throw new InvalidArgumentException("{$campo} nao configurado.");
        }
        $n = (float) $valor;
        if (!is_finite($n) || $n <= 0) {
            throw new InvalidArgumentException("{$campo} precisa ser maior que zero.");
        }
        return $n;
    }

    /** @param mixed $valor */
    private static function numeroNaoNegativoInteiro($valor, string $campo): int
    {
        if (!is_int($valor) && !(is_string($valor) && preg_match('/^\d+$/', $valor))) {
            throw new InvalidArgumentException("{$campo} deve ser inteiro nao negativo.");
        }
        if ((float) $valor < 0 || (float) $valor >= (float)PHP_INT_MAX) {
            throw new InvalidArgumentException("{$campo} fora do limite.");
        }
        return (int) $valor;
    }
}
