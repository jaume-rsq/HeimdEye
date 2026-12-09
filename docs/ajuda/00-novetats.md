---
titol: Novetats
ordre: 0
per: [professors]
actualitzat: 2026-12-01
---

# Novetats

Darrers canvis de HeimdEye, el més nou primer. Les pàgines d'ajuda que han
canviat les darreres dues setmanes surten marcades amb **nou** al menú de l'esquerra.

## 01/12/2026

- **Grups múltiples**: una persona pot ser de més d'un grup-classe del seu curs (un repetidor amb
  mòduls de 1r i de 2n). A la llista de Persones, l'acció **Grups** afegeix o treu d'un grup.
- **`num_taula` passa a ser `ordre`** a tot arreu: plantilles (`{{ ordre }}`), codi dels checks i
  accions (`$HE_ORDRE`), equips i variables. Els que ja hi havia s'han reescrit sols.
- **Usuaris**: filtre per curs, columna **Rols per curs** (una línia per curs) i l'admin global
  marcat amb un escut vermell.

## 30/11/2026

- **Persones per curs**: professors i alumnes es gestionen igual a **Inventari → Persones**. Cada
  persona té una fitxa per curs amb el rol (alumne, professor o admin del curs), els mòduls propis
  i els aliens (només lectura). L'admin global és una marca de l'usuari. Vegeu
  [Inventari](?doc=inventari).
- **Ordre** substitueix la taula: ordena les llistes i a les plantilles és `{{ ordre }}`
  (vegeu 01/12). La **X** passa a ser una variable de la persona.
- Un professor amb entorn de proves (variables o agent) surt al Seguiment dels seus mòduls, però
  mai al leaderboard.
- **Copiar professors** d'un curs a un altre, i l'importador accepta columnes lliures (cada una
  es desa com a variable).

## 28/11/2026

- **Desplegables encadenats coherents**: a totes les llistes, canviar o treure el curs, el grup, el
  mòdul o el bloc buida els que en depenen. Amb un grup triat, només surten els mòduls i els
  alumnes d'aquell grup.
- **Es recorda el curs, el grup i el mòdul** entre les llistes (checks, accions, incidències,
  alumnes, històrics), el leaderboard, el seguiment i l'inventari. Un check, una acció o una
  incidència nous comencen amb el curs i el mòdul que tenies triats.
- **Grups i `# hosts:`**: nou apartat a l'ajuda de l'[Inventari](?doc=inventari). Els plays
  d'Ansible també accepten el nom del tipus d'equip (`router`) a més del grup (`vm_router`).

## 27/11/2026

- **Checks de tipus «incidència»**: no puntuen, no surten als recomptes ni al leaderboard i no
  s'executen a la nit. L'alumne només els veu quan ha rebut l'avaria. Vegeu [Checks](?doc=checks).
- **Incidències**: cada opció pot tenir el seu **símptoma**, que l'alumne llegeix al seu
  seguiment, i cada incidència, els **minuts entre verificacions** (buit: 10).
- L'alumne pot **verificar** l'avaria que té oberta, fins al termini del llançament si n'hi ha.
- **Bloc 12**: nou seeder amb la sessió d'incidències de correu (cinc casos amb sis variants cada
  un). S'ha d'executar a mà i no llança res.

## 06/11/2026

- **Filtres iguals a tot arreu**: a Checks, Accions i els històrics, com a Alumnes i Incidències,
  els filtres s'obren amb la icona de l'embut i s'apliquen amb **Aplicar filtres**. A sobre de la
  llista hi ha els filtres actius, i cadascun es treu amb la ✕.
- **Leaderboard i Seguiment** tenen selector de **curs**, a l'esquerra del de grup.
- **Filtres encadenats** a les llistes de checks, d'accions i d'alumnes: en triar un curs, el
  desplegable de mòduls només mostra els d'aquell curs (i el de grups, els seus grups); en triar
  un mòdul, el de blocs només mostra els del mòdul. Si canvies el de dalt, els de sota es buiden.
  La llista d'accions també es pot filtrar per bloc.

## 02/11/2026

- **Seguiment** més endreçat: cada selector porta el seu títol (Grup, Mòdul, Alumne, Bloc,
  Tasca, Estat) i els filtres van en un quadre al costat del resum del mòdul. Les columnes
  **Pos.**, **Primer assoliment** i **Punts** s'ordenen clicant-ne el títol.
- **Grups-classe** (1r SMIX, 2n SMIX...): es creen a **Administració → Grups**. Un alumne és d'un
  grup i es matricula als mòduls que calgui. S'hi posen des de la llista d'alumnes (**Posar al
  grup**), des de la fitxa o en importar la llista.
- **Leaderboard** i **Seguiment**: a dalt a la dreta, primer el grup i després el mòdul (només els
  que tenen algun alumne del grup). Al seguiment, el quadre del mòdul és el resum del mòdul triat i
  els filtres de bloc, tasca i estat van al costat.
- **Accions** agrupades per bloc i ordenades per posició, com els checks. El filtre de mòdul
  mostra el codi i el nom, i a la taula el mòdul és només el codi.
- **Menú**: Inventari, Administració i Ajuda surten plegats d'entrada, i hi ha la icona al costat
  del nom.

## 01/11/2026

- **Els punts d'un check assolit es mantenen** encara que després falli, doni error o la màquina
  estigui apagada. Al seguiment, l'avís **ara no passa** mostra els que han deixat de passar. Només
  una correcció del professor (no assolit) els treu.

## 29/10/2026

- **Els alumnes poden verificar** un check des del seu seguiment (▶), un cop cada 10 minuts per
  check. Info i Verificar ara són icones.
- **Ajuda nova** sobre el funcionament: [Com funciona](?doc=com-funciona),
  [Executors i exemples](?doc=executors), [Accés i secrets](?doc=acces-i-secrets),
  [Preparar els equips](?doc=preparar-equips) (usuari `heimdeye` i la seva clau) i
  [Desplegament](?doc=desplegament).
- **Ajuda**: aquesta secció, amb un enllaç a la demo pública.
- **Menú** més compacte i sense l'escriptori: en entrar es va directament al leaderboard.
- **Prorrogar** (professors): dates noves d'«actiu fins a» i de data límit per a tots els checks
  d'un bloc (des del seguiment) o per als checks marcats (des de la llista de checks).
- **Llista de checks** agrupada per bloc, amb Verificar i Prorrogar sobre els checks marcats.

## 28/10/2026

- La **correcció del professor** surt a l'historial i mana a l'estat del check.
- El **seguiment** es posa al dia sol mentre hi ha verificacions en marxa, i s'hi pot verificar
  un bloc sencer.
- Les execucions **omeses** (checks que no s'apliquen ara) es veuen al seguiment.
