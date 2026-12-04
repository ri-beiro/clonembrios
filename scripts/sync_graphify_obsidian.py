"""
sync_graphify_obsidian.py
Sincroniza o grafo gerado pelo Graphify diretamente para a estrutura do Obsidian.
Gera notas interligadas em Markdown com [[wikilinks]] e o arquivo visual graph.canvas.
"""
import os
import json
import networkx as nx
import graphify.export as ge

PROJECT_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
GRAPH_JSON = os.path.join(PROJECT_ROOT, "graphify-out", "graph.json")
ANALYSIS_JSON = os.path.join(PROJECT_ROOT, "graphify-out", ".graphify_analysis.json")
OBSIDIAN_VAULT_OUT = os.path.join(PROJECT_ROOT, "graphify-out", "obsidian_vault")

def export_to_obsidian():
    if not os.path.exists(GRAPH_JSON):
        print("[ERRO] graph.json não encontrado. Execute 'graphify extract .' primeiro.")
        return False
    
    with open(GRAPH_JSON, "r", encoding="utf-8") as f:
        data = json.load(f)
    
    G = nx.node_link_graph(data, edges="links")
    
    comms = {}
    if os.path.exists(ANALYSIS_JSON):
        with open(ANALYSIS_JSON, "r", encoding="utf-8") as f:
            analysis = json.load(f)
            comms = {int(k): v for k, v in analysis.get("communities", {}).items()}
            
    os.makedirs(OBSIDIAN_VAULT_OUT, exist_ok=True)
    count = ge.to_obsidian(G, comms, OBSIDIAN_VAULT_OUT)
    ge.to_canvas(G, comms, os.path.join(OBSIDIAN_VAULT_OUT, "graph.canvas"))
    
    print(f"[SUCESSO] {count} notas geradas em '{OBSIDIAN_VAULT_OUT}' com [[wikilinks]] e 'graph.canvas'!")
    return True

if __name__ == "__main__":
    export_to_obsidian()
