<?php
declare(strict_types=1);

/** Busca limitada: 0, 1 ou 2 vínculos existentes alterados; não é um otimizador global. */
final class CascataMinima {
    public static function buscar(array $alvos, array $doadores, array $candidatos, callable $tentar, callable $disponivel): ?array {
        // Primeiro esgota tentativas diretas; só então considera alterações existentes.
        foreach ([0,1,2] as $profundidade) {
            foreach ($alvos as $id) {
                if (!$disponivel()) return null;
                foreach (self::planos((int)$id,$profundidade,$doadores,$candidatos,[]) as $plano) {
                    if (!$disponivel()) return null;
                    if ($tentar($plano)) return $plano;
                }
            }
        }
        return null;
    }

    /** Índice exclusivamente de viagens elegíveis a troca, com horários congelados.
     * A ausência de conflito no índice NÃO comprova disponibilidade. */
    public static function bloqueios(array $doadores, array $intervalos, array $candidatos, int $descanso): array {
        $porMotorista=[];$resultado=[];
        foreach ($doadores as $id=>$mot) {
            if (isset($intervalos[$id])) $porMotorista[$mot][$id]=$intervalos[$id];
        }
        foreach ($candidatos as $id=>$opcoes) {
            if (!isset($intervalos[$id])) continue;
            [$a,$b]=$intervalos[$id];
            foreach ($opcoes as $mot) {
                foreach ($porMotorista[$mot]??[] as $outro=>[$c,$d]) {
                    if ($id===$outro) continue;
                    if ($a < $d+$descanso && $c < $b+$descanso) $resultado[$id][$mot][]=$outro;
                }
            }
        }
        return $resultado;
    }

    /** Prioriza planos que removem os conflitos conhecidos. Mesmo limite de duas
     * trocas, mesmo validador transacional; não transforma estimativa em autorização. */
    public static function buscarOrientada(array $alvos,array $doadores,array $candidatos,array $bloqueios,callable $tentar,callable $disponivel): ?array {
        $vistos=[];
        $avaliar=static function(array $plano) use (&$vistos,$tentar,$disponivel):bool {
            $chave=$plano;ksort($chave);$chave=json_encode($chave,JSON_THROW_ON_ERROR);
            if (isset($vistos[$chave]) || !$disponivel()) return false;
            $vistos[$chave]=true;
            return $tentar($plano);
        };
        foreach ([0,1,2] as $n) {
            foreach ($alvos as $id) {
                if (!$disponivel()) return null;
                foreach (self::orientados((int)$id,$n,$doadores,$candidatos,$bloqueios,[]) as $plano) {
                    if (!$disponivel()) return null;
                    if ($avaliar($plano)) return $plano;
                }
            }
        }
        // Conservar a busca anterior como alternativa: DSR, jornada acumulada
        // e outros impedimentos podem não aparecer no índice. A mesma cota e
        // o mesmo relógio limitam as duas etapas, sem repetir planos avaliados.
        return self::buscar($alvos,$doadores,$candidatos,$avaliar,$disponivel);
    }

    private static function orientados(int $id,int $n,array $doadores,array $candidatos,array $bloqueios,array $usados): Generator {
        $usados[$id]=true;
        foreach ($candidatos[$id]??[] as $mot) {
            if ($mot===($doadores[$id]??null)) continue;
            $impedimentos=array_values(array_filter($bloqueios[$id][$mot]??[],static fn($outro)=>!isset($usados[$outro])));
            // Dois bloqueios simultâneos exigiriam ramificação (fora do escopo).
            if (!$n && !$impedimentos) { yield [$id=>$mot]; continue; }
            if (!$n || count($impedimentos)!==1) continue;
            $outro=$impedimentos[0];
            if (($doadores[$outro]??null)!==$mot) continue;
            foreach (self::orientados((int)$outro,$n-1,$doadores,$candidatos,$bloqueios,$usados) as $resto) {
                if (!in_array($mot,$resto,true)) yield [$id=>$mot]+$resto;
            }
        }
    }

    private static function planos(int $id,int $n,array $doadores,array $candidatos,array $usados): Generator {
        $usados[$id]=true;
        $opcoes=$candidatos[$id]??[];
        $atual=$doadores[$id]??null;
        if (!$n) {
            foreach ($opcoes as $mot) {
                if ($mot!==$atual) yield [$id=>$mot];
            }
            return;
        }
        foreach ($doadores as $outro=>$mot) {
            if (isset($usados[$outro]) || $mot===$atual || !in_array($mot,$opcoes,true)) continue;
            foreach (self::planos((int)$outro,$n-1,$doadores,$candidatos,$usados) as $resto) {
                // Não alternar o mesmo motorista na mesma cadeia. É conservador:
                // pode deixar alternativas válidas fora da busca.
                if (!in_array($mot,$resto,true)) yield [$id=>$mot]+$resto;
            }
        }
    }
}
