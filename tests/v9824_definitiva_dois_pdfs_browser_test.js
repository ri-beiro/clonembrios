// V98.24 — Definitiva de um faturamento em DOIS PDFs que se complementam (ex.: "Definitiva" + "pallets dedicados").
// As viagens do faturamento ficam nos dias seguintes (entregas); a prévia tem de conciliá-las nesses dias.
// Uso (servidor apontando para a CÓPIA descartável do banco — este teste CONFIRMA a definitiva):
//   MBESCALA_URL=http://127.0.0.1:8091/ DEFINITIVA_PDFS=parte1.pdf,parte2.pdf DEFINITIVA_DIA=<dia do faturamento> \
//   NODE_PATH=$(npm root -g) node tests/v9824_definitiva_dois_pdfs_browser_test.js
// Os PDFs ficam fora do repositório (dados reais de operação).
const { chromium } = require('playwright');
const URL_BASE = process.env.MBESCALA_URL || '';
const PDFS = (process.env.DEFINITIVA_PDFS || '').split(',').filter(Boolean);
const DIA = process.env.DEFINITIVA_DIA;
if (!/:8091\//.test(URL_BASE) || PDFS.length !== 2 || !DIA) {
  console.error('SKIP: defina MBESCALA_URL (servidor da cópia de teste, porta 8091), DEFINITIVA_PDFS=a.pdf,b.pdf e DEFINITIVA_DIA.');
  process.exit(2);
}
const br = d => d.slice(8, 10) + '/' + d.slice(5, 7);

(async () => {
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
  const erros = [];
  p.on('pageerror', e => erros.push(e.message));
  let falhas = 0, total = 0;
  const ok = (cond, nome) => { total++; if (cond) console.log('PASS', nome); else { falhas++; console.log('FAIL', nome); } };
  const previa = async () => {
    await p.waitForSelector('#modal-definitiva.open', { timeout: 90000 }).catch(() => {});
    await p.waitForFunction(() => !document.querySelector('#definitiva-corpo .fa-spinner')
      && document.querySelector('#definitiva-corpo .definitiva-indicadores, #definitiva-corpo .definitiva-alerta'), null, { timeout: 120000 }).catch(() => {});
    return p.evaluate(() => app._definitiva?.previa || null);
  };

  await p.goto(URL_BASE, { waitUntil: 'networkidle' });
  await p.$eval('[data-view="view-gantt-veiculos"]', e => e.click());
  await p.waitForFunction(() => typeof app !== 'undefined' && !!app.frotaPlanejamento, null, { timeout: 30000 });
  for (let i = 0; i < 8; i++) {
    if (await p.evaluate(d => d >= app.frotaPlanejamento.inicio && d <= app.frotaPlanejamento.fim, DIA)) break;
    const atual = await p.evaluate(() => app.frotaPlanejamento.inicio); await p.evaluate(() => app.navegarSemanaVeic(1));
    await p.waitForFunction(a => app.frotaPlanejamento && app.frotaPlanejamento.inicio !== a, atual, { timeout: 30000 });
  }
  await p.waitForSelector(`.mb-week-def-btn[data-dia="${DIA}"]`, { timeout: 30000 });

  // 1) Só o primeiro PDF: parcial → complementar, mas conciliado nos dias das viagens.
  let [seletor] = await Promise.all([p.waitForEvent('filechooser'), p.click(`.mb-week-def-btn[data-dia="${DIA}"]`)]);
  ok(seletor.isMultiple(), '1. o seletor aceita vários PDFs de uma vez');
  await seletor.setFiles(PDFS[0]);
  let r = await previa();
  const titulo = await p.locator('#definitiva-titulo').innerText();
  ok(r && /faturamento \d\d\/\d\d/.test(titulo), '2. a prévia é identificada pelo faturamento do PDF: ' + titulo);
  ok(r && r.dias.length >= 1 && r.dias.every(d => d > DIA), '3. viagens conciliadas nos dias seguintes ao faturamento: ' + (r && r.dias.join(',')));
  const conciliadas = v => ['alterada', 'sem_alteracao', 'nova', 'mantida'].includes(v.situacao);
  const n1 = r ? r.viagens.filter(conciliadas).length : 0;
  ok(r && n1 >= r.viagens.length * 0.8, `4. a maioria das rotas do 1º PDF foi conciliada (${n1}/${r && r.viagens.length})`);
  ok(r && !r.avisos.some(a => a.includes('pertence a este dia')), '5. sem "Nenhuma rota do PDF pertence a este dia"');
  ok(r && r.tipo === 'complementar' && r.contagens.standby === 0, '6. 1º PDF sozinho é COMPLEMENTAR (nada em stand-by)');
  ok(await p.locator('#definitiva-corpo .definitiva-tabela th', { hasText: 'Dia' }).count() === 1 || (r && r.dias.length === 1), '7. tabela mostra o dia de cada rota');

  // 2) "Adicionar PDF": soma o segundo arquivo → a definitiva fica completa.
  [seletor] = await Promise.all([p.waitForEvent('filechooser'), p.click('#definitiva-adicionar')]);
  await seletor.setFiles(PDFS[1]);
  await p.waitForFunction(() => app._definitiva?.arquivos?.length === 2, null, { timeout: 60000 });
  r = await previa();
  ok((await p.locator('#definitiva-sub').innerText()).includes('2 PDF(s)'), '8. a prévia soma os dois PDFs');
  ok(r && r.tipo === 'completa', '9. os dois PDFs juntos formam a definitiva COMPLETA: ' + (r && r.tipo));
  const n2 = r ? r.viagens.filter(conciliadas).length : 0;
  ok(r && n2 > n1 && r.dias.length >= 2, `10. rotas dos dois PDFs conciliadas em ${r && r.dias.map(br).join(', ')} (${n2})`);
  ok(r && r.contagens.standby * 4 < n2, `11. stand-by só para poucas ausências do faturamento (${r && r.contagens.standby})`);
  ok(r && r.contagens.total_definitiva >= n2 - r.contagens.standby, '12. total da definitiva conta as viagens do faturamento');

  // 3) Confirma: versões gravadas nos dias das viagens.
  await p.click('#definitiva-confirmar');
  await p.waitForFunction(() => !document.querySelector('#modal-definitiva.open'), null, { timeout: 180000 }).catch(() => {});
  const statusTxt = await p.locator('#frota-definitiva-status').innerText();
  ok(r && r.dias.every(d => statusTxt.includes(br(d))), '13. confirmação informa a versão de cada dia: ' + statusTxt.slice(0, 160));
  await p.waitForFunction(() => !!app.frotaPlanejamento?.definitivas, null, { timeout: 30000 }).catch(() => {});
  await p.waitForTimeout(1500);
  const selos = await p.evaluate(dias => dias.filter(d => !!app.frotaPlanejamento?.definitivas?.[d]), r ? r.dias.filter(d => d <= '9999') : []);
  ok(r && selos.length === r.dias.filter(d => d >= DIA).length, '14. os dias das viagens ficam marcados com a definitiva: ' + selos.join(','));

  // 4) Os dois de novo, de uma vez: agora complementar (já existe a completa), nada vai para stand-by.
  [seletor] = await Promise.all([p.waitForEvent('filechooser'), p.click(`.mb-week-def-btn[data-dia="${DIA}"]`)]);
  await seletor.setFiles(PDFS);
  r = await previa();
  ok(r && r.tipo === 'complementar' && r.contagens.standby === 0, '15. reimportar os dois depois da completa é COMPLEMENTAR, sem stand-by');
  ok(r && r.viagens.filter(conciliadas).length === n2, '16. reimportação concilia as mesmas rotas');
  await p.evaluate(() => app.fecharDefinitiva());

  ok(erros.length === 0, '17. sem erros de JavaScript' + (erros.length ? ': ' + erros.join(' | ') : ''));
  console.log(`\n${total - falhas}/${total} cenários aprovados${falhas ? ` — ${falhas} FALHA(S)` : ''}`);
  await b.close();
  process.exit(falhas ? 1 : 0);
})();
