/* V98.8: leitura local do Excel; nenhuma chamada de API. */
'use strict';
importScripts('xlsx.full.min.js','malha-v985.js?v=98.10');
self.onmessage=async ({data})=>{
    try {
        const bytes=await data.file.arrayBuffer();
        const parsed=MalhaV985.lerArquivo(bytes,data.file.name,data.cd,XLSX,fase=>self.postMessage({tipo:'fase',fase}));
        self.postMessage({tipo:'resultado',parsed});
    }catch(e){self.postMessage({tipo:'erro',msg:e.message||'Falha na leitura do Excel.'});}
};
