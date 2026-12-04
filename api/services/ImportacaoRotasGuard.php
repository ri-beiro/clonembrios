<?php
/**
 * Fase 3.1 — comparações sem efeitos colaterais para importação da malha.
 * Datas absolutas das paradas NÃO definem recorrência: preserva os offsets
 * entre dias e o dia_semana cadastrado na rota.
 */
final class ImportacaoRotasGuard {
    /** Compara os campos que afetam a programação, ignorando só o deslocamento
     * absoluto do calendário de uma planilha semanal. */
    public static function diferencas(array $atual, array $nova, ?array $calculo): array {
        $mudancas = [];
        $camposBase = [
            'grupo_exigido' => (string)($nova['grupo_exigido'] ?? ''),
            'dia_semana' => (string)($nova['dia_semana'] ?? ''),
            'situacao' => in_array(($nova['situacao'] ?? null), ['Ativa', 'Inativa'], true)
                ? $nova['situacao'] : (string)($atual['situacao'] ?? 'Ativa'),
            'is_restrito' => (($nova['grupo_exigido'] ?? '') === 'Restrito') ? 1 : (int)($atual['is_restrito'] ?? 0),
        ];
        foreach ($camposBase as $campo => $valor) {
            if (!self::igual($atual[$campo] ?? null, $valor, $campo)) $mudancas[] = $campo;
        }
        if ($calculo !== null) {
            foreach (['primeira_loja_hora', 'ultima_loja_hora', 'tempo_pegada_minutos',
                'tempo_pegada_decimal', 'distancia_cd_loja1_km', 'horario_saida',
                'duracao_estimada_hs', 'tempo_jornada_total_minutos', 'is_pernoite',
                'eh_pernoite_calculado', 'qtd_dias_rota'] as $campo) {
                if (!self::igual($atual[$campo] ?? null, $calculo[$campo] ?? null, $campo)) {
                    $mudancas[] = $campo;
                }
            }
            if (self::assinaturaParadas($atual['paradas_json'] ?? null)
                !== self::assinaturaParadas($nova['paradas'] ?? [])) {
                $mudancas[] = 'paradas';
            }
        }
        return $mudancas;
    }

    private static function igual($anterior, $proposto, string $campo): bool {
        if ($anterior === null || $proposto === null) return $anterior === $proposto;
        if (in_array($campo, ['duracao_estimada_hs', 'distancia_cd_loja1_km', 'tempo_pegada_decimal'], true)) {
            // Esses campos usam DECIMAL(...,2): cada centesimo persistivel
            // precisa participar da protecao da programacao existente.
            return (int)round((float)$anterior * 100) === (int)round((float)$proposto * 100);
        }
        if (in_array($campo, ['primeira_loja_hora', 'ultima_loja_hora', 'horario_saida'], true)) {
            $normalizar = static fn ($valor) => strlen((string) $valor) === 5 ? $valor . ':00' : (string) $valor;
            return $normalizar($anterior) === $normalizar($proposto);
        }
        return (string)$anterior === (string)$proposto;
    }

    /** Compara a sequência e os intervalos entre dias, não as datas reais. */
    public static function assinaturaParadas($paradas): ?string {
        if (is_string($paradas)) $paradas = json_decode($paradas, true);
        if (!is_array($paradas) || !$paradas || !array_is_list($paradas)) return null;
        $itens = [];
        foreach ($paradas as $p) {
            if (!is_array($p)) return null;
            $data = trim((string)($p['data'] ?? ''));
            $hora = trim((string)($p['hora'] ?? ''));
            $sigla = strtoupper(trim((string)($p['sigla'] ?? '')));
            if ($sigla === '' || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) return null;
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data)) $fmt = '!Y-m-d';
            elseif (preg_match('/^\d{1,2}\/\d{1,2}\/\d{2}$/D', $data)) $fmt = '!n/j/y';
            elseif (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/D', $data)) $fmt = '!n/j/Y';
            else return null;
            $dt = DateTimeImmutable::createFromFormat($fmt, $data);
            $errors = DateTimeImmutable::getLastErrors();
            if (!$dt || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) return null;
            $itens[] = [
                'sigla' => $sigla, 'data' => $dt->format('Y-m-d'),
                'hora' => strlen($hora) === 5 ? $hora . ':00' : $hora,
                'endereco' => strtoupper(preg_replace('/\s+/u', ' ', trim((string)($p['endereco'] ?? '')))),
            ];
        }
        usort($itens, static fn($a, $b) => strcmp($a['data'].' '.$a['hora'], $b['data'].' '.$b['hora']));
        $primeira = new DateTimeImmutable($itens[0]['data']);
        $saida = [];
        foreach ($itens as $i) {
            $dias = (int)$primeira->diff(new DateTimeImmutable($i['data']))->format('%r%a');
            $saida[] = [$i['sigla'], $dias, $i['hora'], $i['endereco']];
        }
        return json_encode($saida, JSON_UNESCAPED_UNICODE);
    }
}
