// V98.24 — Botão da definitiva no cabeçalho do dia (Gantt de veículos).
// Uso: MBESCALA_URL=http://127.0.0.1:8090/ DEFINITIVA_PDF=<pdf> DEFINITIVA_DIA=2026-12-17 \
//      NODE_PATH=$(npm root -g) node tests/v9824_definitiva_cabecalho_browser_test.js
// Só abre a prévia (não confirma): não altera o banco.
const { chromium } = require('playwright');
const URL_BASE = process.env.MBESCALA_URL || 'http://127.0.0.1:8090/';
const PDF = process.env.DEFINITIVA_PDF;
const DIA = process.env.DEFINITIVA_DIA;
if (!PDF || !DIA) { console.error('SKIP: defina DEFINITIVA_PDF e DEFINITIVA_DIA (dia de hoje ou futuro).'); process.exit(2); }

(async () => {
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
  const erros = [];
  p.on('pageerror', e => erros.push(e.message));
  let falhas = 0, total = 0;
  const ok = (cond, nome) => { total++; if (cond) console.log('PASS', nome); else { falhas++; console.log('FAIL', nome); } };
  const diaAberto = () => p.locator('#modal-gantt-dia-veic.open').count();

  await p.goto(URL_BASE, { waitUntil: 'networkidle' });
  await p.$eval('[data-view="view-gantt-veiculos"]', e => e.click());
  await p.waitForLoadState('networkidle');
  // Navega até a semana do dia de teste.
  await p.waitForFunction(() => typeof app !== 'undefined' && !!app.frotaPlanejamento, null, { timeout: 30000 });
  for (let i = 0; i < 8; i++) {
    const tem = await p.evaluate(d => !!app.frotaPlanejamento && d >= app.frotaPlanejamento.inicio && d <= app.frotaPlanejamento.fim, DIA);
    if (tem) break;
    const atual = await p.evaluate(() => app.frotaPlanejamento.inicio); await p.evaluate(() => app.navegarSemanaVeic(1));
    await p.waitForFunction(a => app.frotaPlanejamento && app.frotaPlanejamento.inicio !== a, atual, { timeout: 30000 });
  }
  await p.waitForSelector('#gantt-veic-head .mb-week-day-button', { timeout: 30000 });
  await p.waitForSelector(`.mb-week-def-btn[data-dia="${DIA}"]`, { timeout: 10000 }).catch(() => {});

  const botao = p.locator(`.mb-week-def-btn[data-dia="${DIA}"]`);
  ok(await botao.count() === 1, '1. cabeçalho do dia tem o botão compacto da definitiva');
  ok(await p.locator('.mb-week-def-btn').count() >= 1 && await p.locator('#gantt-veic-head th .mb-week-day-button .mb-week-def-btn').count() === 0,
    '2. botão fica fora do botão que abre os horários do dia');
  const passado = await p.evaluate(() => { const d = new Date(); d.setDate(d.getDate() - 1); return app._dataFrotaISO(d); });
  ok(await p.locator(`.mb-week-def-btn[data-dia="${passado}"]`).count() === 0, '3. dia já encerrado não oferece importação');

  // Clique no botão: abre o seletor de arquivo e NÃO abre a visualização de horários.
  const [seletor] = await Promise.all([p.waitForEvent('filechooser', { timeout: 5000 }).catch(() => null), botao.click().catch(() => null)]);
  ok(!!seletor, '4. clique abre a seleção do PDF');
  ok(await diaAberto() === 0, '5. clique não abre a visualização de horários');
  if (seletor) {
    await seletor.setFiles(PDF);
    await p.waitForSelector('#modal-definitiva.open', { timeout: 60000 }).catch(() => {});
    await p.waitForFunction(() => document.querySelector('#definitiva-corpo .definitiva-indicadores, #definitiva-corpo .definitiva-alerta'), null, { timeout: 90000 }).catch(() => {});
    ok(await p.locator('#modal-definitiva.open').count() === 1, '6. importação abre a prévia da definitiva');
    const titulo = await p.locator('#definitiva-titulo').innerText();
    ok(titulo.includes(DIA.slice(8, 10) + '/' + DIA.slice(5, 7)) || /faturamento \d\d\/\d\d/.test(titulo), '7. prévia identifica o dia ou o faturamento da definitiva');
    ok(await p.locator('#definitiva-corpo .definitiva-indicadores').count() === 1, '8. prévia calculada (indicadores em colunas)');
    ok(await diaAberto() === 0, '9. visualização de horários continua fechada durante a prévia');
    await p.click('#modal-definitiva button[onclick*="fecharDefinitiva"]').catch(() => p.evaluate(() => app.fecharDefinitiva()));
  }

  // Expansão do dia preservada e sem botão de importação dentro dela.
  await p.locator(`#gantt-veic-head .mb-week-day-button`).first().click();
  await p.waitForTimeout(500);
  ok(await diaAberto() === 1, '10. clique no dia continua abrindo os horários');
  ok(await p.locator('#modal-gantt-dia-veic').getByRole('button', { name: /Confirmar Definitiva/ }).count() === 0,
    '11. visualização de horários não tem mais o botão de importação');
  ok(erros.length === 0, '12. sem erros de JavaScript' + (erros.length ? ': ' + erros.join(' | ') : ''));
  console.log(`\n${total - falhas}/${total} cenários aprovados${falhas ? ` — ${falhas} FALHA(S)` : ''}`);
  await b.close();
  process.exit(falhas ? 1 : 0);
})();
