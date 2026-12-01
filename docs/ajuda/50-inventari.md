---
titol: Inventari i variables
ordre: 50
per: [professors]
actualitzat: 2026-12-01
---

# Inventari i variables

Menú **Inventari**, amb un selector de mòdul i pestanyes:

- **Alumnes**: cada persona avaluada del mòdul amb els seus equips i variables. El botó ▶ prova la connexió. Un clic a
  un alumne mostra què rep i d'on surt cada valor. Es mostra el valor de cada tipus d'equip en una taula **AlumnesxTipusEquip**.
- **Equips**: els tipus d'equip (pve, router, dns...) amb el nom, l'adreça i les credencials als tres nivells possibles: Global, Curs o Mòdul.
- **Variables**: Es mostren les variables i els tres nivells possibles.Es destaca en negreta, el valor que tindria preferencia.
- **Secrets**: contrasenyes i claus. El valor no es torna a mostrar mai. Es mostren també pels tres nivells i s'indica si es fa servir.

## Persones

Menú **Inventari → Persones**. Professors i alumnes es gestionen igual: cada persona és un usuari
(el correu amb què entra) i té **una fitxa per curs**. La fitxa porta:

- **Rol** en aquell curs: *alumne*, *professor* o *admin del curs* (ho pot tot dins del curs,
  menys crear cursos). L'**admin global** és una marca de l'usuari (Administració → Usuaris).
- **Mòduls propis**: l'alumne hi està matriculat; el professor l'imparteix i el pot editar.
- **Mòduls aliens**: només de lectura, per veure què fa un altre professor.
- **Ordre**: un número que ordena les llistes («03 · Nom»). A les plantilles és `{{ ordre }}`
  (amb dues xifres: `03`) i al codi, `$HE_ORDRE`.
- **Grups**: els grups-classe del curs on és. Pot ser de més d'un (per exemple, un repetidor amb
  mòduls de 1r i de 2n); el curs i el cicle sí que són únics. A la llista, l'acció **Grups**
  afegeix o treu les persones marcades d'un grup.
- **Variables pròpies**: parelles clau-valor de la persona, per exemple `x`. Es poden afegir les
  que calguin.

Un professor també pot tenir **entorn de proves** (variables pròpies o agent). Si en té, els checks
dels seus mòduls s'hi executen i surt al Seguiment, però **mai al leaderboard**.

**Copiar professors** (a dalt de la llista) crea les fitxes dels professors d'un curs al curs
nou, amb el mateix rol i els mòduls que tenen el mateix codi.

**Importar llista** accepta, com a mínim, les columnes `alumne` (el nom) i `email`. Opcionals:
`taula` (o `ordre`), `rol` i `usuari`. Cada columna més es desa com a variable de la persona. La
llista de l'aula de sempre (`xarxa, taula, alumne, email, alum`) funciona igual, i la X hi surt com
a variable (20 + taula).

## Nivells

Variables, equips i secrets tenen un nivell: global, curs o mòdul. Mana el més concret. Una
variable pròpia d'un alumne fa una excepció només per a ell.

## Grups i `# hosts:`

Els **grups** són els tipus d'equip de la pestanya **Equips** (pve, router, dns...). No es
defineixen enlloc més: crear un tipus d'equip és crear un grup.

- `# hosts: pve` (executor ssh) vol dir: l'equip de tipus `pve` de cada alumne. Amb
  `# hosts: pve, router` s'executa a tots dos, un rere l'altre.
- El `hosts:` d'un play d'Ansible funciona igual: `- hosts: pve`.
- Cada tipus d'equip té un **Nom** i un **Grup Ansible** (p. ex. `router` i `vm_router`). Tots dos
  serveixen, a `# hosts:` i a Ansible. Si no hi ha cap motiu per fer-los diferents, posa'ls iguals.
- Un equip **únic** (p. ex. el servidor Zabbix) és el mateix per a tots els alumnes.
- Ansible també fa un grup per alumne (`taula01`, `taula02`...) amb tots els seus equips, i el grup
  `alumnes` amb tots els alumnes. `all` no es pot fer servir: cal dir els grups concrets.
- HeimdEye no deixa desar codi amb un grup que el mòdul no té.

## Plantilles

Un valor pot fer servir altres variables: `{{ ordre }}`, `{{ xarxa_aula | host(3) }}` (tercera
adreça útil de la xarxa), `{{ ip_pve | octet(4) }}`.

Els secrets mai no arriben en clar a un equip d'alumne. HeimdEye no deixa desar codi que ho faria.
