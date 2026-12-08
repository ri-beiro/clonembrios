# V98.9 — Simplificação do registro e diagnóstico MySQL (base V98.8)

- As 50 novas rotas internas recebem a proposta de grupo Entrega C, conforme decisão operacional. Grupos existentes preservados. Sugere dia editável somente quando todas as paradas estão na mesma data e os marcadores concordam com o calendário. Registrar sem dia não publica aquela rota; pendências continuam bloqueantes.
- Coluna F: TRU-FT/JD → TRUCK; CAR → CARRETA; VUC → VUC; TOC → TOCO. Outras categorias e combinações ficam em revisão. Não cria autorizações de placas, não habilita substituições, não garante capacidade física.
- Retira checkbox. O botão Registrar revisão continua sendo a ação explícita, enviando os parâmetros já exigidos pela API. Mantém a vigência, motivo, autenticação, token, trava e transação. A fonte gravada recebe propostas de cadastro geradas pelo servidor; a estrutura do hash de prévia anterior permanece estável.
- Erros PDO exibem SQLSTATE e código MySQL, sem SQL interno. O erro anterior não identifica a causa. Consultar revisões antes de repetir; se a tabela faltar, aplicar a migration V98.7 original no banco correto (DDL, commit implícito, requer autorização e backup). Se houver permissão insuficiente, solicitar conferência da conta da aplicação; não conceder privilégios indiscriminados.
- Não modifica tempos, CXS, regras de offload, TomTom, escalas, cadastros operacionais ou vínculos de veículos. Não implementa versionamento por viagem nem ativa automaticamente a nova malha. As travas de publicação V98.7 permanecem.

## Instalação
Aplicar os cinco arquivos de execução sobre V98.8. Ctrl+F5. Consultar revisões; verificar tabela no banco do site com SQL de diagnóstico (somente leitura). Caso ausente, executar a migration V98.7 original incluída, somente se autorizado. Reabrir prévia, revisar os dias não sugeridos, informar vigência/motivo e registrar. Se falhar, informar SQLSTATE e código MySQL retornados. A correção não foi testada no servidor MySQL corporativo.

## Testes locais
66 verificações novas com o JSON real, 15 de revisão, 7 transacionais simuladas, 22 de diagnóstico, 8 parser JS, 5 Chromium com API simulada e worker real em Blob; sintaxe PHP/JS aprovada. A confirmação removida foi refletida no teste anterior do popup. Rollback restaura os cinco arquivos de execução e o teste de navegador original. Não remove a tabela ou revisões.
