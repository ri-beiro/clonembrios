<?php
/** Compatibilidade com ações legadas; a política única fica no controlador consolidado. */
require_once __DIR__ . '/VeiculosController.php';
class TiposVeiculoController {
    private $controller;
    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $this->controller = new VeiculosController($sigla_cd, $perfil);
    }
    public function processRequest($action) {
        $map = ['listar' => 'listarTipos', 'salvar' => 'salvarTipo', 'excluir' => 'excluirTipo'];
        $this->controller->processRequest($map[$action] ?? $action);
    }
}
