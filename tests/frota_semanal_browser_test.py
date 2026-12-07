"""Auto Preencher Frota: HTTP real e consulta da Matriz (fixture isolada)."""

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


def executar_auto(page, quantidade, novas, pendentes):
    painel = page.locator("#frota-semanal-painel")
    respostas = []
    def registrar(response):
        if response.url.endswith(PREVIA) or response.url.endswith(CONFIRMAR):
            respostas.append(response)
    page.on("response", registrar)
    try:
        page.get_by_role("button", name="Auto Preencher Frota").click()
        expect(painel).to_be_visible()
        expect(painel.get_by_role("status")).to_contain_text("Processamento concluído", timeout=180000)
        expect(painel.locator("#frota-semanal-total")).to_contain_text(f"{quantidade}/{quantidade} viagens analisadas")
        expect(painel.locator("#frota-semanal-total")).to_contain_text(f"{novas} confirmadas")
        expect(painel.locator("#frota-semanal-acumuladas li")).to_have_count(pendentes)
        assert painel.locator("#frota-semanal-confirmar").count() == 0
        assert painel.locator("#frota-semanal-motivo").count() == 0
        assert all(r.status == 200 for r in respostas)
        previas = [r.json() for r in respostas if r.url.endswith(PREVIA)]
        gravacoes = [r for r in respostas if r.url.endswith(CONFIRMAR)]
        assert sum(d["segmento"]["analisadas"] for d in previas) == quantidade
        assert sum(r.json()["alocadas"] for r in gravacoes) == novas
        assert all(r.request.post_data_json["motivo"].startswith("Auto Preencher Frota") for r in gravacoes)
        expect(painel.locator("#frota-semanal-resumo")).to_contain_text("Compatibilidade física desconhecida")
        return previas, gravacoes
    finally:
        page.remove_listener("response", registrar)


def testar(page):
    semana, dia, fixture = semana_fixture()
    proposta, bloqueada = fixture["proposta"], fixture["bloqueada"]
    admin, viewer = Client(USUARIO), Client("auditor_view")
    assert admin.json(PREVIA, "POST", payload={"inicio": semana})[0] == 403
    assert viewer.json(PREVIA, "POST", payload={"inicio": semana}, csrf=True)[0] == 403
    # O endpoint de prévia continua somente leitura, mesmo que a UI agora confirme automaticamente.
    code, dados = admin.json(PREVIA, "POST", csrf=True, payload={"inicio":semana,"segmentado":True,"limite":5})
    assert code == 200, dados
    elegivel = next(item for item in dados["propostas"] if item["id_escala"] == proposta["escala"])
    assert elegivel["id_veiculo"] == proposta["veiculo"]
    assert elegivel["inicio_ocupacao"].endswith("09:30:00") and elegivel["fim_ocupacao"].endswith("12:15:00")
    categorias = {item["id_escala"]: item["categoria"] for item in dados["pendencias"]}
    for nome,categoria in [("bloqueada","INDISPONIVEL"),("sem_dados","SEM_DADOS"),("inviavel","INVIAVEL"),("aguardando","AGUARDANDO_RECURSO")]:
        assert categorias[fixture[nome]["escala"]] == categoria
    assert vinculo_na_matriz(admin, dia, proposta) is None
    code, parada = admin.json("/api/veiculos_paradas/salvar", "POST", csrf=True, payload={
        "id_veiculo": proposta["veiculo"], "tipo_parada": "Manutencao", "data_inicio": dia + " 09:31:00", "data_fim": dia + " 09:35:00", "motivo": "Parada concorrente sintética"})
    assert code == 200, parada
    corpo = dict(inicio=semana, segmentado=True, apos=dados["segmento"]["apos"], limite=5, token=dados["token"], motivo="Confirmação sintética desatualizada")
    assert admin.json(CONFIRMAR,"POST",csrf=True,payload=corpo)[0] == 409
    assert vinculo_na_matriz(admin, dia, proposta) is None
    assert admin.json(f"/api/veiculos_paradas/excluir?id={parada['id']}", "DELETE", csrf=True, payload={"motivo": "Encerramento de parada sintética"})[0] == 200
    print("PASS prévia de API somente leitura e alteração concorrente invalida token")
    page.locator("#week-nav-veic").get_by_role("button", name="Próx.").click()
    previas, gravacoes = executar_auto(page, 5, 1, 4)
    assert int(vinculo_na_matriz(admin, dia, proposta)) == proposta["veiculo"]
    assert vinculo_na_matriz(admin, dia, bloqueada) is None
    codigo, repeticao = admin.json(CONFIRMAR,"POST",csrf=True,payload=gravacoes[0].request.post_data_json)
    assert codigo == 200 and repeticao["idempotente"] is True
    painel = page.locator("#frota-semanal-painel")
    page.set_viewport_size({"width":390,"height":844})
    page.wait_for_function("document.documentElement.scrollWidth <= innerWidth + 1", timeout=5000)
    painel.get_by_role("button",name="Fechar",exact=True).click()
    print("PASS um clique grava uma atribuição, quatro pendências e recibo idempotente")


def testar_segmentos(page):
    semana, dia, fixture = semana_fixture(segmentos=True)
    admin, viewer = Client(USUARIO), Client("auditor_view")
    dados_base = {"inicio":semana,"segmentado":True}
    assert admin.json(PREVIA,"POST",payload=dados_base)[0] == 403
    assert viewer.json(PREVIA,"POST",payload=dados_base,csrf=True)[0] == 403
    assert admin.json(PREVIA,"POST",payload=dados_base,csrf=True,extra_headers={"X-MBEscala-CD":"CDNE"})[0] == 409
    assert admin.json(PREVIA,"POST",payload={"inicio":semana},csrf=True)[0] == 409
    proxima_semana = page.locator("#week-nav-veic").get_by_role("button",name="Próx.")
    proxima_semana.click(); proxima_semana.click()
    previas, gravacoes = executar_auto(page,101,2,99)
    assert len(previas) == 21 and len(gravacoes) == 2
    assert int(vinculo_na_matriz(admin,dia,fixture["proposta"])) == fixture["proposta"]["veiculo"]
    assert int(vinculo_na_matriz(admin,dia,fixture["ultima"])) == fixture["ultima"]["veiculo"]
    page.locator("#frota-semanal-painel").get_by_role("button",name="Fechar",exact=True).click()
    executar_auto(page,99,0,99)
    print("PASS 101 viagens, dois lotes gravados automaticamente, retomada preserva as alocações")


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
            expect(page.get_by_role("button", name="Auto Preencher Frota")).to_be_enabled(timeout=3000)
            if args.segmentos:
                testar_segmentos(page)
            elif not args.somente_controle:
                testar(page)
        finally:
            browser.close()
