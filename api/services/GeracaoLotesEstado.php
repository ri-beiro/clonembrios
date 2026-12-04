<?php
declare(strict_types=1);
/** Estado estritamente interno; nunca aceite dados de fila enviados pelo navegador. */
final class GeracaoLotesEstado
{
    public const LIMITE = 8;
    public static function restaurar(array &$motoristas, array &$estado): void
    {
        if (!isset($estado['ordem'])) {
            $estado['ordem'] = array_keys($motoristas);
            $estado['base'] = [];
            $estado['rotacionados'] = [];
            foreach ($motoristas as $id=>$m) $estado['base'][$id] = [(int)$m['posicao_fila'], $m['horas_semana']];
            return;
        }
        if (count($estado['ordem']) !== count($motoristas)) throw new DomainException('A disponibilidade mudou. Confira o planejamento.');
        $ordenados = [];
        foreach ($estado['ordem'] as $id) {
            if (!isset($motoristas[$id], $estado['base'][$id])) throw new DomainException('A disponibilidade mudou. Confira o planejamento.');
            $m = $motoristas[$id];
            $m['posicao_fila'] = in_array((int)$id, $estado['rotacionados'], true) ? 999999 : $estado['base'][$id][0];
            $m['horas_semana'] = $estado['base'][$id][1];
            $ordenados[$id] = $m;
        }
        $motoristas = $ordenados;
    }
    public static function rotacoesNovas(array &$estado, array $ids): array
    {
        $novos=[];
        foreach ($ids as $id) {
            $id=(int)$id;
            if (in_array($id,$estado['rotacionados'],true)) continue;
            $estado['rotacionados'][]=$id;$novos[]=$id;
        }
        return $novos;
    }
}
