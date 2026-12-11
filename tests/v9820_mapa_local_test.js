const assert=require('node:assert/strict');const {extrair,numero}=require('../js/mapa-local-v9820.js');
assert.deepEqual(extrair({type:'Point',coordinates:[-46.1,-23.1]}).pontos,[[-46.1,-23.1]]);
assert.equal(extrair({type:'LineString',coordinates:[[-46.1,-23.1],[-46.2,-23.2]]}).linhas.length,1);
assert.equal(extrair({type:'FeatureCollection',features:[{type:'Feature',geometry:{type:'Point',coordinates:[-46.1,-23.1]}}]}).pontos.length,1);
assert.throws(()=>extrair({type:'Point',coordinates:[-181,-23]}));assert.throws(()=>extrair({type:'Point',coordinates:['-46',-23]}));assert.throws(()=>extrair({type:'FeatureCollection',features:[]}));assert.equal(numero('-23,55',90),-23.55);assert.equal(numero('',90),null);assert.equal(numero('91',90),null);console.log('9 verificações mapa local OK');
