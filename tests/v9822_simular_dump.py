import re,json
from pathlib import Path
import argparse
parser=argparse.ArgumentParser(description='Simulação heurística de frota CDFT; somente leitura, sem conexão ao banco.')
parser.add_argument('dump',type=Path)
args=parser.parse_args()
s=args.dump.read_text()
tok=re.compile(r"'(?:[^'\\]|\\.)*'|NULL|-?\d+(?:\.\d+)?|[(),]")
def tbl(n):
 n=n+'_mbescala'; cols=re.findall(r'^  `([^`]+)` ',re.search(r'CREATE TABLE `'+n+r'` \((.*?)\n\) ENGINE=',s,re.S)[1],re.M); out=[]
 for m in re.finditer(r'INSERT INTO `'+n+r'`(?: \(([^)]*)\))? VALUES (.*?);\n',s,re.S):
  if m[1]: cols=re.findall(r'`([^`]+)`',m[1])
  for x in tok.findall(m[2]):
   if x=='(': row=[]
   elif x==')':
    assert len(row)==len(cols),(n,len(row),len(cols));out.append(dict(zip(cols,row)))
   elif x!=',': row.append(None if x=='NULL' else re.sub(r'\\(.)',lambda m:{'n':'\n','r':'\r','t':'\t','0':'\0','b':'\b','Z':'\x1a'}.get(m[1],m[1]),x[1:-1]) if x[0]=="'" else float(x) if '.' in x else int(x))
 return out
from datetime import datetime,timedelta
from collections import Counter,defaultdict
D={n:tbl(n) for n in ['rotas','escalas','malha_viagem_snapshot','veiculos','tipos_veiculo','veiculo_rotas','veiculos_paradas','execucao_temporal_eventos']}
R={r['id']:r for r in D['rotas']}; S={s['id_escala']:s for s in D['malha_viagem_snapshot']}; V={v['id']:v for v in D['veiculos'] if v['sigla_cd']=='CDFT'}; T={t['id']:t for t in D['tipos_veiculo'] if t['sigla_cd']=='CDFT'}; L=defaultdict(list); P=defaultdict(list); E=defaultdict(list)
for l in D['veiculo_rotas']:
 if l['id_veiculo'] in V and V[l['id_veiculo']]['id_tipo_veiculo'] in T:L[l['id_rota']].append(l)
for p in D['veiculos_paradas']:
 if p['id_veiculo'] in V:P[p['id_veiculo']].append((datetime.fromisoformat(p['data_inicio']),datetime.fromisoformat(p['data_fim'])))
for e in D['execucao_temporal_eventos']:
 if e['sigla_cd']=='CDFT':E[e['id_escala']].append(e)
def prog(e):
 r=S.get(e['id'],R.get(e['id_rota'],{})); h=e['hora_saida_manual'] or e['hora_saida_snapshot'] or r.get('horario_saida'); d=e['duracao_manual'] if e['duracao_manual'] is not None else e['duracao_snapshot_hs'] if e['duracao_snapshot_hs'] is not None else r.get('duracao_estimada_hs');
 try:return datetime.fromisoformat(e['data_escala']+' '+h),float(d)
 except:return None,None
def janela(e,vid):
 h,d=prog(e);t=T[V[vid]['id_tipo_veiculo']];base=h+timedelta(seconds=round(d*3600)); fim=base+timedelta(minutes=max(0,e['atraso_minutos'] or 0));
 for ev in sorted(E[e['id']],key=lambda x:x['id'],reverse=True):
  a=json.loads(ev['dados']);p=a.get('programacao',{});
  if a.get('aplicado') and p.get('fim') and a.get('fim_operacional_local') and datetime.fromisoformat(p['fim'])==base:
   fim=max(base,datetime.fromisoformat(a['fim_operacional_local']));break
 return h-timedelta(minutes=t['tempo_carregamento_minutos']),fim+timedelta(minutes=t['tempo_setup_minutos'])
allsc=[e for e in D['escalas'] if e['id_rota'] in R and R[e['id_rota']]['sigla_cd']=='CDFT' and e['status_escala']!='Cancelada' and S.get(e['id'],R[e['id_rota']])['grupo_exigido']!='MOD-AVI-FT']
def sim(ini,fim):
 a=datetime.fromisoformat(ini);b=datetime.fromisoformat(fim)+timedelta(days=1);occ=defaultdict(list);use=Counter();base=len([e for e in allsc if ini<=e['data_escala']<=fim and e['id_veiculo']]);week=[e for e in allsc if ini<=e['data_escala']<=fim];pending=[e for e in week if not e['id_veiculo']];bad=[]
 def add(vid,st,en):
  occ[vid].append((st,en));use[vid]+=max(0,(min(b,en)-max(a,st)).total_seconds())
 for e in D['escalas']:
  vid=e['id_veiculo'];h,d=prog(e)
  if vid in V and V[vid]['id_tipo_veiculo'] in T and e['status_escala']!='Cancelada' and h is not None and d is not None:
   add(vid,*janela(e,vid))
 novas=[];mot=Counter()
 for e in sorted(pending,key=lambda e:(e['data_escala'],prog(e)[0] or datetime.min,e['id'])):
  h,d=prog(e);r=S.get(e['id'],R[e['id_rota']]);
  if h is None or d is None or d<=0:mot['programacao']+=1;continue
  if e['status_escala'] not in ['Prevista','Extra Pendente','Confirmada'] or r['situacao']!='Ativa' or e['confirmado_pdf'] or e['atraso_minutos']:mot['protegida/inativa']+=1;continue
  ls=L[e['id_rota']];cs=[l for l in ls if V[l['id_veiculo']]['status']=='Disponivel'];cs.sort(key=lambda l:({'Primaria':0,'Secundaria':1}.get(l['prioridade'],2),use[l['id_veiculo']],V[l['id_veiculo']]['placa'],l['id_veiculo']));
  for l in cs:
   vid=l['id_veiculo'];st,en=janela(e,vid)
   if any(st<y and en>x for x,y in occ[vid]+P[vid]):continue
   add(vid,st,en);novas.append((e,vid));break
  else:mot['sem_vinculo' if not ls else 'sem_disponivel' if not cs else 'conflito']=mot['sem_vinculo' if not ls else 'sem_disponivel' if not cs else 'conflito']+1
 # validate pairwise all added occupancy against others, candidate constraints by construction
 print(json.dumps(dict(semana=[ini,fim],total=len(week),base=base,pendentes=len(pending),novas=len(novas),sem_motorista_novas=sum(not e['id_motorista'] for e,v in novas),pernoite_novas=sum(bool(S.get(e['id'],R[e['id_rota']])['is_pernoite']) for e,v in novas),final=base+len(novas),motivos=mot,placas_novas=len(set(v for e,v in novas))),ensure_ascii=False))
sim('2026-12-13','2026-12-19');sim('2026-12-20','2026-12-26')
