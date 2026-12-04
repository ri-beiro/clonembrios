<?php
/** Compatibilidade de grupos; mantém intactas as travas de jornada e folga. */
final class MotoristaElegibilidade {
    public const GRUPO_FLEXIVEL = 'Carreteiros OU Entrega C';
    public const TREINAMENTO = ['Treinamento Carreta', 'Treinamento Truck'];

    public static function emTreinamento(?string $grupo): bool {
        return in_array($grupo, self::TREINAMENTO, true);
    }

    /** Legado: rotas grupo_exigido=Restrito são Carreta restrita, mesmo sem flag gravada. */
    public static function exigeAjudante(array $rota): bool {
        return (int)($rota['is_restrito'] ?? 0) === 1
            || (string)($rota['grupo_exigido'] ?? '') === 'Restrito';
    }

    public static function grupoRotaValido(string $grupo): bool {
        return in_array($grupo, ['', 'Carreteiros', 'Entrega C', 'Inspecao', 'Inspecão', 'Gerente', 'Restrito', 'Transferencia', self::GRUPO_FLEXIVEL], true);
    }

    public static function compativel(array $motorista, array $rota): bool {
        // Uma única demanda com duas alternativas. As restrições de cada
        // alternativa continuam sendo aplicadas pelo mesmo validador legado.
        if (($rota['grupo_exigido'] ?? '') === self::GRUPO_FLEXIVEL) {
            foreach (['Carreteiros', 'Entrega C'] as $alternativa) {
                if (self::compativel($motorista, array_replace($rota, ['grupo_exigido'=>$alternativa]))) return true;
            }
            return false;
        }
        $grupo = (string)($motorista['grupo'] ?? '');
        $exigido = (string)($rota['grupo_exigido'] ?? '');
        $restrita = self::exigeAjudante($rota);
        if (self::emTreinamento($grupo)) return false;

        // Exclusividade do grupo principal: subgrupos nunca conferem restrição.
        if ($exigido === 'Entrega C' && $restrita) return $grupo === 'Restrito Entrega C';
        if (($exigido === 'Carreteiros' && $restrita) || $exigido === 'Restrito') {
            return $grupo === 'Restrito'; // Restrito Carreta — valor interno histórico.
        }
        if ($grupo === 'Restrito Entrega C' || $grupo === 'Restrito') return false;

        // Transferência permanece exclusiva do grupo principal correspondente.
        if ($grupo === 'Transferencia') return $exigido === 'Transferencia';
        if ($exigido === 'Transferencia') return false;
        if ($exigido === '') return !$restrita; // Inspeção/rotas internas legadas sem restrição.
        if ($grupo === $exigido) return true;
        $adicionais = array_filter(array_map('trim', explode(',', (string)($motorista['grupos_adicionais'] ?? ''))));
        return !in_array($exigido, ['Restrito', 'Restrito Entrega C'], true)
            && in_array($exigido, $adicionais, true);
    }
}
