"""Prévia semanal → confirmação pela UI, HTTP real e consulta da Matriz."""

import argparse
from datetime import datetime, timedelta
import json
import os
from pathlib import Path
import subprocess
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

from audit_security_http_test import BASE, PASSWORD, Client


PREVIA = "/api/veiculo_alocacao/semanal_previa"
CONFIRMAR = "/api/veiculo_alocacao/semanal_confirmar"
USUARIO = os.environ.get("MBESCALA_TEST_USER", "auditor_admin")


def login(browser):
    page = browser.new_page(viewport={"width": 1440, "height": 900}, timezone_id="America/Sao_Paulo")
    page.goto(BASE + "/login.php")
    page.locator("#username").fill(USUARIO)
    page.locator("#senha").fill(PASSWORD)
    page.locator("#loginBtn").click()
    page.wait_for_url("**/index.php")
    page.goto(BASE + "/index.php#view-gantt-veiculos")
    expect(page.locator("#view-gantt-veiculos")).to_be_visible()
    return page


def semana_fixture(segmentos=False):
    hoje = datetime.now(ZoneInfo("America/Sao_Paulo")).date()
    domingo = hoje + timedelta(days=7 - (hoje.weekday() + 1) % 7)
    if segmentos:
        domingo += timedelta(days=7)
    segunda = domingo + timedelta(days=1)
    php = os.environ.get("MBE_TEST_PHP", "php")
    helper = Path(__file__).with_name("frota_semanal_browser_fixture.php")
    argumentos = [php, str(helper), segunda.isoformat()]
    if segmentos:
        argumentos.append("--segmentos")
    fixture = subprocess.check_output(argumentos, text=True)
    return domingo.isoformat(), segunda.isoformat(), json.loads(fixture)


def vinculo_na_matriz(admin, dia, viagem):
    codigo, dados = admin.json(f"/api/escala/dashboard?data={dia}")
    assert codigo == 200
    return next(item for item in dados["escalas"] if int(item["id"]) == viagem["escala"])["id_veiculo_db"]


def testar(page):
    semana, dia, fixture = semana_fixture()
    proposta = fixture["proposta"]
    bloqueada = fixture["bloqueada"]
    admin = Client(USUARIO)
    viewer = Client("auditor_view")
    assert admin.json(PREVIA, "POST", payload={"inicio": semana})[0] == 403
    assert viewer.json(PREVIA, "POST", payload={"inicio": semana}, csrf=True)[0] == 403

    nav = page.locator("#week-nav-veic")
    nav.get_by_role("button", name="Próx.").click()
    calcular = page.get_by_role("button", name="Gerar prévia semanal")
    painel = page.locator("#frota-semanal-painel")
    mensagem = painel.get_by_role("status")
    confirmar = painel.get_by_role("button", name="Confirmar atribuições")
    motivo = painel.get_by_role("textbox", name="Motivo da confirmação")

    def abrir_previa():
        if painel.is_visible():
            painel.get_by_role("button", name="Fechar prévia").click()
        with page.expect_response(lambda response: response.url.endswith(PREVIA)) as consulta:
            calcular.click()
        resposta = consulta.value
        painel.locator("#frota-semanal-continuar").uncheck()
        assert resposta.status == 200, resposta.text()
        return resposta.json()

    dados = abrir_previa()
    elegivel = next(item for item in dados["propostas"] if item["id_escala"] == proposta["escala"])
    assert elegivel["id_veiculo"] == proposta["veiculo"]
    assert elegivel["inicio_ocupacao"].endswith("09:30:00"), elegivel
    assert elegivel["fim_ocupacao"].endswith("12:15:00"), elegivel
    categorias = {item["id_escala"]: item["categoria"] for item in dados["pendencias"]}
    assert categorias[bloqueada["escala"]] == "INDISPONIVEL", categorias
    assert categorias[fixture["sem_dados"]["escala"]] == "SEM_DADOS", categorias
    assert categorias[fixture["inviavel"]["escala"]] == "INVIAVEL", categorias
    assert categorias[fixture["aguardando"]["escala"]] == "AGUARDANDO_RECURSO", categorias
    resumo = dados["resumo"]
    assert resumo["processadas"] == dados["segmento"]["analisadas"]
    assert resumo["processadas"] == resumo["propostas"] + resumo["pendentes"]
    assert resumo["pendentes"] == sum(resumo[c] for c in ("indisponiveis", "inviaveis", "sem_dados", "aguardando_recurso"))
    assert dados["compatibilidade_fisica"] == "UNKNOWN"
    expect(painel.locator("#frota-semanal-resumo")).to_contain_text("Compatibilidade física desconhecida")
    expect(painel.locator("#frota-semanal-resumo")).to_contain_text("Já alocadas na semana")
    expect(painel.get_by_role("table")).to_contain_text(proposta["placa"])
    expect(painel.locator("#frota-semanal-pendencias")).to_contain_text(bloqueada["rota"])
    expect(confirmar).to_be_disabled()
    assert vinculo_na_matriz(admin, dia, proposta) is None
    print("PASS prévia sem gravação, janela de carregamento/setup, quatro categorias e capacidade física desconhecida")

    code, parada = admin.json("/api/veiculos_paradas/salvar", "POST", csrf=True, payload={
        "id_veiculo": proposta["veiculo"], "tipo_parada": "Manutencao",
        "data_inicio": dia + " 09:31:00", "data_fim": dia + " 09:35:00",
        "motivo": "Parada concorrente sintética",
    })
    assert code == 200, parada
    motivo.fill("Confirmação sintética com prévia desatualizada")
    with page.expect_response(lambda response: response.url.endswith(CONFIRMAR)) as acao:
        confirmar.click()
    assert acao.value.status == 409, acao.value.text()
    expect(mensagem).to_contain_text("Gere uma nova prévia.")
    expect(confirmar).to_be_hidden()
    assert vinculo_na_matriz(admin, dia, proposta) is None
    assert admin.json(f"/api/veiculos_paradas/excluir?id={parada['id']}", "DELETE", csrf=True,
                      payload={"motivo": "Encerramento de parada sintética"})[0] == 200
    print("PASS alteração de manutenção invalida a prévia, sem gravação")

    abrir_previa()
    painel.get_by_role("button", name="Fechar prévia").click()
    nav.get_by_role("button", name="Próx.").click()
    expect(painel).to_be_hidden()
    nav.get_by_role("button", name="Ant.").click()
    abrir_previa()
    page.set_viewport_size({"width": 390, "height": 844})
    expect(painel.get_by_role("heading")).to_be_visible()
    page.wait_for_function("document.documentElement.scrollWidth <= innerWidth + 1", timeout=5000)
    diretorio_evidencias = os.environ.get("MBESCALA_EVIDENCE_DIR")
    if diretorio_evidencias:
        saida = Path(diretorio_evidencias)
        saida.mkdir(parents=True, exist_ok=True)
        painel.screenshot(path=saida / "previa-frota-mobile.png")
    motivo.fill("Confirmação sintética após conferir as viagens")
    requisicoes = []
    page.on("request", lambda request: requisicoes.append(request) if request.url.endswith(CONFIRMAR) else None)
    with page.expect_response(lambda response: response.url.endswith(CONFIRMAR)) as acao:
        confirmar.evaluate("(button) => { button.form.requestSubmit(); button.form.requestSubmit(); }")
    resposta = acao.value
    assert resposta.status == 200, resposta.text()
    assert resposta.json()["alocadas"] >= 1
    assert resposta.json()["compatibilidade_fisica"] == "UNKNOWN"
    expect(mensagem).to_contain_text("confirmada")
    assert len(requisicoes) == 1
    assert int(vinculo_na_matriz(admin, dia, proposta)) == proposta["veiculo"]
    assert vinculo_na_matriz(admin, dia, bloqueada) is None
    codigo, repeticao = admin.json(CONFIRMAR, "POST", csrf=True, payload=resposta.request.post_data_json)
    assert codigo == 200 and repeticao["idempotente"] is True, repeticao
    print("PASS semana invalida a interface, confirmação única e reenvio idempotente sincronizam a Matriz")

    painel.get_by_role("button", name="Fechar prévia").click()
    revisao = abrir_previa()
    assert revisao["resumo"]["alocadas_na_semana"] >= 1
    assert all(item["id_escala"] != proposta["escala"] for item in revisao["propostas"])
    painel.get_by_role("button", name="Fechar prévia").click()
    page.locator("#sidebarToggle").click()
    seletor = page.get_by_label("Centro de Distribuição", exact=True)
    seletor.select_option("CDNE")
    page.wait_for_function("window.APP_SESSION?.sigla_cd === 'CDNE'")
    expect(painel).to_be_hidden()
    print("PASS troca de CD descarta a prévia e a interface permanece responsiva")


def testar_segmentos(page):
    semana, dia, fixture = semana_fixture(segmentos=True)
    admin = Client(USUARIO)
    viewer = Client("auditor_view")
    dados_base = {"inicio": semana, "segmentado": True}
    assert admin.json(PREVIA, "POST", payload=dados_base)[0] == 403
    assert viewer.json(PREVIA, "POST", payload=dados_base, csrf=True)[0] == 403
    assert admin.json(PREVIA, "POST", payload=dados_base, csrf=True,
                      extra_headers={"X-MBEscala-CD": "CDNE"})[0] == 409
    assert admin.json(PREVIA, "POST", payload={"inicio": semana}, csrf=True)[0] == 409
    print("PASS acesso, CSRF, CD e cliente legado acima de 100 pelo HTTP")

    proxima_semana = page.locator("#week-nav-veic").get_by_role("button", name="Próx.")
    proxima_semana.click()
    proxima_semana.click()
    painel = page.locator("#frota-semanal-painel")
    mensagem = painel.get_by_role("status")
    progresso = painel.locator("#frota-semanal-progresso")
    confirmar = painel.get_by_role("button", name="Confirmar atribuições")
    motivo = painel.get_by_role("textbox", name="Motivo da confirmação")
    with page.expect_response(lambda response: response.url.endswith(PREVIA)) as primeira:
        page.get_by_role("button", name="Gerar prévia semanal").click()
    assert primeira.value.status == 200, primeira.value.text()
    primeiro = primeira.value.json()
    painel.locator("#frota-semanal-continuar").uncheck()
    assert primeiro["segmento"]["analisadas"] == 5 and primeiro["segmento"]["sem_veiculo"] == 101
    expect(progresso).to_contain_text("Depois deste lote: 96")
    expect(painel.get_by_role("button", name="Avançar sem confirmar este lote")).to_be_visible()
    expect(confirmar).to_be_disabled()
    assert vinculo_na_matriz(admin, dia, fixture["proposta"]) is None
    motivo.fill("Confirmação sintética do primeiro lote")
    with page.expect_response(lambda response: response.url.endswith(CONFIRMAR)) as primeiro_commit:
        confirmar.click()
    assert primeiro_commit.value.status == 200, primeiro_commit.value.text()
    assert primeiro_commit.value.json()["alocadas"] == 1
    expect(mensagem).to_contain_text("1 atribuição confirmada")

    page.set_viewport_size({"width": 390, "height": 844})
    # V98.3: lotes de cinco, sem avanço automático neste teste.
    for _ in range(19):
        with page.expect_response(lambda response: response.url.endswith(PREVIA)) as intermediaria:
            painel.get_by_role("button", name="Abrir próximo lote").click()
        assert intermediaria.value.status == 200, intermediaria.value.text()
        dados = intermediaria.value.json()
        assert dados["segmento"]["analisadas"] == 5 and not dados["propostas"]
        expect(confirmar).to_be_hidden()
    with page.expect_response(lambda response: response.url.endswith(PREVIA)) as segunda:
        painel.get_by_role("button", name="Abrir próximo lote").click()
    assert segunda.value.status == 200, segunda.value.text()
    ultimo = segunda.value.json()
    assert ultimo["segmento"]["analisadas"] == 1 and ultimo["segmento"]["anteriores"] == 99
    assert ultimo["propostas"][0]["id_escala"] == fixture["ultima"]["escala"]
    expect(progresso).to_contain_text("Antes deste lote: 99")
    expect(painel.locator("#frota-semanal-proximo")).to_be_hidden()
    expect(painel.locator("#frota-semanal-refazer")).to_be_hidden()
    page.wait_for_function("document.documentElement.scrollWidth <= innerWidth + 1", timeout=5000)
    diretorio = os.environ.get("MBESCALA_EVIDENCE_DIR")
    if diretorio:
        painel.screenshot(path=Path(diretorio) / "frota-ultimo-lote-mobile.png")
    motivo.fill("Confirmação sintética do último lote")
    with page.expect_response(lambda response: response.url.endswith(CONFIRMAR)) as ultimo_commit:
        confirmar.click()
    assert ultimo_commit.value.status == 200, ultimo_commit.value.text()
    expect(mensagem).to_contain_text("1 atribuição confirmada")
    assert int(vinculo_na_matriz(admin, dia, fixture["proposta"])) == fixture["proposta"]["veiculo"]
    assert int(vinculo_na_matriz(admin, dia, fixture["ultima"])) == fixture["ultima"]["veiculo"]
    with page.expect_response(lambda response: response.url.endswith(PREVIA)) as voltar:
        painel.get_by_role("button", name="Voltar ao início da semana").click()
    assert voltar.value.json()["segmento"]["sem_veiculo"] == 99
    print("PASS Chromium desktop e mobile percorrem 101 viagens, aprovam dois lotes e retornam às 99 pendências")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--somente-controle", action="store_true", help="Exercita o controle antes de semear a fixture.")
    parser.add_argument("--segmentos", action="store_true", help="Exercita lotes de até cinco em uma semana de 101 viagens.")
    args = parser.parse_args()
    if os.environ.get("MBESCALA_ISOLATED_TEST") != "1":
        raise SystemExit("Use somente a cópia sintética descartável.")
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=os.environ.get("CHROMIUM_PATH", "/usr/bin/chromium"),
                                    args=["--no-sandbox", "--disable-gpu"])
        try:
            page = login(browser)
            expect(page.get_by_role("button", name="Gerar prévia semanal")).to_be_enabled(timeout=3000)
            if args.segmentos:
                testar_segmentos(page)
            elif not args.somente_controle:
                testar(page)
        finally:
            browser.close()
