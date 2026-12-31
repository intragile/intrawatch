# Változásnapló

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)

[English](CHANGELOG.md) | Magyar

Az IntraWatch minden lényeges változása itt olvasható. A formátum a
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) ajánlását követi, a
verziószámozás pedig a [Semantic Versioning](https://semver.org/) szabályait.

## [1.4.2] - 2026-12-30

Biztonsági kiadás: frissített függőségek, új példányokon a monitor- és
csatornaszerkesztők elől elzárt privát hálózatok, korlátok az élő frissítések
websocket-szerverén, szigorúbb ellenőrzési hálózati szabályok és tisztább,
visszakövethető image. Egy kis migráció létrehozza az `instance_settings`
táblát, amelyet az 1.4.1 figyelmen kívül hagy, így az 1.4.1 továbbra is
visszaállítható az image visszacserélésével. Mielőbbi frissítés ajánlott.

**Teendő:** az 1.4.1-ről vagy korábbiról frissített példányon a monitorok és
az értesítési csatornák továbbra is elérik a privát hálózatokat, és minden
induláskor figyelmeztetés kerül a naplóba, amíg be nem állítod a
`CHECK_PRIVATE_NETWORKS` változót. Ha olyanok is szerkeszthetnek monitort vagy
csatornát, akikre nem bíznád a belső szolgáltatásaidat, állítsd `deny`-re
(előtte a `php artisan intrawatch:network-policy` megmutatja, mit blokkolna);
különben állítsd `allow`-ra. Egy új példány alapból tilt; belső szolgáltatások
figyeléséhez állítsd `allow`-ra.

### Biztonság

- A `CHECK_PRIVATE_NETWORKS` (`allow` vagy `deny`) dönti el, hogy a monitorok
  és az értesítési csatornák elérhetik-e a loopback, a privát, a megosztott
  (CGNAT), a link-local, a unique-local és a fenntartott hálózatokat. Eddig
  mindenki, aki monitort vagy csatornát szerkeszthetett, a `monitors:write`
  vagy `notifications:write` jogú API-tokeneket és bármely munkaterület
  tulajdonosát is beleértve, a gépet a saját hálózatára csatlakoztathatta, és
  a válaszok egyes részeit visszaolvashatta. A `deny` ezeket a célokat minden
  ellenőrzéstípusnál, átirányításnál, proxynál és csatornánál elutasítja; új
  példányon ez az alapértelmezés, a frissített példányok a változó
  beállításáig a korábbi viselkedést tartják meg (lásd a fenti teendőt). A
  tiltott célok üzenete `Blocked by network policy`. `deny` esetén a proxyt
  használó monitor a hosztnév helyett az ellenőrzött IP-címet adja át a
  proxynak, így a proxy saját DNS-e nem vezetheti privát címre; a csak a proxy
  által feloldható nevek ekkor `Proxy connection failed` hibát adnak, a
  geo-DNS pedig az IntraWatch gépét követi. A `Host` fejléc, az SNI és a
  tanúsítvány-ellenőrzés megtartja a hosztnevet.
- A PHP-függőségek a meglévő verziótartományokon belül frissültek
  (Laravel 13.50, Symfony 7.4.28, Reverb 1.15, Fortify 1.45, Carbon 3.17,
  Guzzle 7.19, CommonMark 2.13, egulias/email-validator 4.0.7). Minden
  Symfony-komponens a 7.4 hosszú támogatású ágon van: a Laravellel érkezett
  8.0-s és 8.1-es komponensek visszakerültek 7.4-re, és ott is maradnak. A
  Symfony polyfillek (1.x) és contractok (3.x) saját verzióvonalon vannak, és
  a jelenlegi kiadásukon maradnak; ugyanazok a kompatibilitási tesztek és
  függőségaudit vonatkoznak rájuk. A `composer audit` nem jelez advisoryt. A javított 27 magas súlyosságú
  advisory: PKSA-q5t3-8g8c-p7t9, PKSA-drj8-zmg7-q2hs és PKSA-vkg8-98zx-4wms
  (email-validator, amely az e-mail csatornák és a meghívók címzettjeit
  ellenőrzi), PKSA-7567-ypy7-f3yn / CVE-2026-142610 (framework),
  PKSA-1hwp-1kw4-h5vb (Reverb, csak scaling módban), PKSA-m2sm-vwsc-j9wy
  (Guzzle), CVE-2026-149628, CVE-2026-149603 és CVE-2026-151726
  (HttpFoundation), CVE-2026-149617 és CVE-2026-133743 (HttpKernel),
  CVE-2026-149604, CVE-2026-149605 és CVE-2026-149606 (Mime),
  CVE-2026-133761, CVE-2026-151725, CVE-2026-149613, CVE-2026-149614,
  CVE-2026-149609 és CVE-2026-149611 (Serializer), valamint hét a passkey-
  csomagokban (PKSA-ktqk-pv7f-ynkv, PKSA-wc8v-81qh-4vd5, PKSA-378j-s2kq-5433,
  PKSA-51x2-hcjg-hjwy, PKSA-73wk-b4rq-m6qs, PKSA-dns6-y2zs-tvqb,
  PKSA-rw88-g4yh-mc3d), amelyeket az IntraWatch nem futtat, mert a passkey
  nincs bekapcsolva. A többit nem elemeztük egyenként; tekintse őket
  relevánsnak. A spomky-labs/cbor-php közepes súlyosságú
  PKSA-mrw2-86qh-r9n4 (GHSA-g5f9-xc77-6mhq) advisoryja is javítva van
  (3.5.2); a csomagot csak a passkey-csomagok használják.
- Az élő frissítések websocket-szervere alapértelmezésben legfeljebb 500
  kapcsolatot és kapcsolatonként 20 csatornát fogad
  (`REVERB_APP_MAX_CONNECTIONS`, `REVERB_APP_MAX_CHANNELS_PER_CONNECTION`), és
  saját memóriakorláttal fut (`REVERB_MEMORY_LIMIT`, 256M), így websocket-
  kliensek tömege már nem tudja kimeríteni sem őt, sem a konténert. A korlát
  PHP heap-korlát: maga a folyamat egy flood alatt kb. 286 MB-ot mért, és a
  következő újraindulásáig e közelében maradhat, ezért a konténer
  méretezésénél kb. 300 MB-ot számolj neki (lásd a README-t). Egy élő
  frissítés továbbítása 5 másodperc után feladja (`REVERB_PUBLISH_TIMEOUT`).
- Az ellenőrzések nem érnek el egy tiltott címet az azt beágyazó IPv6
  formákon (SIIT, helyi NAT64, Teredo) keresztül sem, a `0.0.0.0` és a `::`
  pedig loopbacknek számít, így a `127.0.0.0/8` vagy a `::1` tiltása őket is
  lefedi. Az Azure WireServer (`168.63.129.16`) bekerült a mindig tiltott
  felhős metaadat-végpontok közé.
- Frissültek az admin felület fordítási és build-könyvtárai (vue-i18n 11.7,
  Vite 7.3.8).

### Docker-image

- PHP 8.5.14 és FrankenPHP 1.14.3 alapon készül. Minden alap-image digesthez
  rögzített, és az image a kiadási commit tiszta exportjából épül: az 1.4.1-es
  image helyi fejlesztői fájlokat is tartalmazott (titkot nem), ezek
  eltűntek. Az `org.opencontainers.image.revision` és `created` a commitot
  nevezi meg; az image SBOM-ot és build-provenance-t visz (aláírás még
  nincs). A `scripts/verify-image-archive.sh` egy archívum digestjeit a build
  manifesthez méri; a kiadási útmutató mostantól megkülönbözteti az index-, a
  platform-manifest- és a config-digestet.
- A websocket-szerver több indítási kísérletet kap, így a leállítása nem
  állíthatja le a konténert.

### Dokumentáció

- Javítva: egy külső MySQL- vagy PostgreSQL-adatbázis kiesése jelenleg
  leállítja a konténert (javítás az 1.4.3-ban); az image-ben nincs Redis-
  kliens; egy értesítést összesen 5-ször próbál elküldeni; az Uptime Kuma
  push tokenek 32–48 karakter esetén maradnak meg; a meghívókhoz valódi
  levelező kell.
- Új: a gyorsindítás beállítja az `APP_URL`-t, konzisztens mentési eljárás,
  a `ping` beállítása rootless Dockerhez, az importált Kuma-monitorok azonnal
  ellenőriznek, hacsak nem szüneteltetve importáljuk őket, a több hostos
  shard-figyelmeztetések, valamint az új Biztonság és Ismert korlátok
  szakasz, a [SECURITY.md](SECURITY.md) és a
  [CONTRIBUTING.md](CONTRIBUTING.md) fájllal.

## [1.4.1] - 2026-11-21

Az alkalmazás mostantól ugyanazt a jelet viseli, mint a weboldala, az
intrawatch.eu.

### Admin felület

- A logó, a favicon és az alkalmazásikon az intrawatch.eu sávos jelét
  használja a korábbi pulzusjel helyett, így az alkalmazás és a weboldala
  ugyanazt a márkát viseli.

## [1.4.0] - 2026-11-11

A címkék használata egy pillantással: a Címkék oldal megszámolja és
kilistázza az egyes címkék monitorjait, és az API is megadja ezt a számot.

### Admin felület

- A Címkék oldal megmutatja, hány monitor használja az egyes címkéket, és a
  törlés megerősítése is megnevezi, hány monitorról kerül le a címke. A számra
  kattintva a címkére szűrt monitorlista nyílik meg.

### API

- A címkék válaszaiban új `monitors_count` mező adja meg, hány monitor
  használja a címkét, a szüneteltetetteket is beleszámítva.

### Docker-image

- Laravel 13.42-re és frissített függőségekre épül.

## [1.3.0] - 2026-11-10

Fejlesztési napló és kereshető magyar–angol kézikönyv az alkalmazásban,
Címkék oldal, belső incidensek, valamint jelszómódosítás és a bejelentkezések
kezelése a fiókbeállításokban.

### Admin felület

- A főmenüben új Fejlesztési napló oldal sorolja fel a kiadásokat a felület
  nyelvén; ahol egy verziónak nincs fordítása, ott az angol szöveg jelenik meg.
- A főmenüben új, kereshető Súgó érhető el magyarul és angolul. Az első
  monitortól az értesítéseken, incidenseken, karbantartásokon és
  státuszoldalakon át a munkaterületig, az API-tokenekig, az eseménynaplóig, az
  importálásig és a fiókbeállításokig mindent leír; minden fejezetnek van
  tartalomjegyzéke, és a leírt képernyőkre mutató hivatkozásai.
- Az új monitor űrlapja eddig kikapcsolva küldte el a tanúsítvány-, DNS- és
  lejárati változásokról szóló értesítést, ezért a felületen létrehozott TLS- és
  domain-monitorok nem figyelmeztettek a közelgő lejáratra. Mostantól ez az
  értesítés alapból be van kapcsolva, és a kapcsoló felirata is megnevezi, mire
  vonatkozik. A korábban létrehozott TLS- és domain-monitoroknál érdemes
  ellenőrizni és bekapcsolni.
- A push monitor űrlapján beállítható a várt jelentkezési időköz és az
  újrapróbálkozási időköz. Eddig ezek nem jelentek meg, ezért a felületen
  létrehozott push monitor az alapértelmezett időközt várta, függetlenül attól,
  milyen gyakran fut a feladat.
- A monitor űrlapjának címkeválasztójában új címke is létrehozható: a beírt
  névhez megjelenik a „… címke létrehozása” sor. Eddig címkét csak az API-n
  vagy Uptime Kuma-importtal lehetett létrehozni.
- A magyar felület és a meghívó e-mail mindenhol magázó, és a szóhasználat
  egységes: az akadozó állapot és a hozzá tartozó beállítások, riasztások
  mindenhol „Akadozik” néven szerepelnek, a „figyelő” helyett „monitor”, az
  „állapotoldal” helyett „státuszoldal” áll.
- Az incidens megjelölhető Csak belsőként. A belső incidens egyetlen
  státuszoldalon, annak hírcsatornáiban, összesítőjében és jelvényein sem
  jelenik meg, akkor sem, ha nyilvános oldalon szereplő monitort érint; eddig
  egy ilyen monitor kijelölése a frissítéseivel együtt közzétette az
  incidenst. Amíg a kapcsoló ki van kapcsolva, az incidens űrlapja figyelmeztet
  erre, az incidenslista pedig megjelöli a belső incidenseket.
- Az új monitor űrlapja már csak az aktív alapértelmezett értesítési
  csatornákat jelöli ki előre, ahogy a szerver is; a kikapcsolt csatornák
  eddig szintén bekerültek.
- Az angol felület, a kézikönyv és az e-mailek egységesen amerikai
  helyesírást használnak (például „email”, „color”, „analyze”).
- Sötét témában a színes gombok és címkék szövege sötét: a fehér szöveg a
  világos kitöltésen alig olvasható volt, és minden elsődleges gomb
  letiltottnak tűnt.
- Mobilon a fejléc kapcsolatjelzője rövid feliratot mutat („Nincs
  kapcsolat”), és nem csúszik rá a logóra; a teljes szöveg buborékban
  olvasható.
- A Súgóban egy másik fejezet akkor is a lap tetején nyílik meg, ha közben
  nyelvet vált, és a betöltési hiba is a lap tetején jelenik meg.
- A Fiók és biztonság oldalon új Jelszó módosítása rész található: a
  jelenlegi jelszó, az új jelszó és annak megismétlése. Ez a böngésző
  bejelentkezve marad, minden más bejelentkezés megszűnik, és a rendszer az
  összes API-tokent visszavonja, ahogy a jelszó visszaállításakor is. Eddig
  jelszót csak visszaállítással lehetett változtatni.
- Ugyanitt a Bejelentkezések rész sorolja fel azokat az eszközöket, amelyeken
  be van jelentkezve, a böngészővel, az IP-címmel és az utolsó aktivitással,
  és megjelöli ezt az eszközt. A Kijelentkezés minden más eszközről gomb a
  jelszó megadása után minden más bejelentkezést megszüntet; az API-tokenek
  továbbra is működnek.
- A Bejelentkezések listában minden más eszköznek saját Kijelentkeztetés
  gombja van. Megerősítés után jelszó nélkül megszünteti azt az egy
  bejelentkezést; a többi eszköz bejelentkezve marad, de a munkamenetük
  lejárta után újra be kell jelentkezniük, mert a „Maradjak bejelentkezve”
  beállítás mindegyiken megszűnik.
- A Munkaterület kezelése menüben új Címkék oldal található: itt
  létrehozhatja, átnevezheti, átszínezheti és törölheti a munkaterület
  címkéit. A színhez tíz előre megadott árnyalat közül választhat, vagy
  #rrggbb formában adhat meg egyénit. A törölt címke minden monitorról
  lekerül, de a monitorok tovább működnek. Címkét csak a monitorok
  kezelésére jogosult tagok módosíthatnak, a többiek csak megtekinthetik.
- A címkék chipjein a szöveg színe a háttérhez igazodik, így minden
  címkeszín mellett jól olvasható marad.
- Minden fő képernyő címe mellett megjelenik egy ? ikon, amely a súgó
  megfelelő fejezetét nyitja meg, a szerkesztőkben és a riasztási naplóban
  közvetlenül a vonatkozó szakasznál.
- A súgó fejezeteiben képernyőképek mutatják a monitorlistát, az új monitor és
  az új csatorna űrlapját, az incidensfrissítést és a státuszoldal elrendezését.
  A képeket demóadatokból az `npm run manual:screenshots` készíti újra.

### API

- A `GET /api/v1/changelog`, `/changelog/latest` és `/changelog/{version}`
  végpont biztonságosan szűrt HTML-ként adja vissza a kiadási jegyzeteket, az
  `Accept-Language` fejléc vagy a `locale` lekérdezési paraméter nyelvén.
- A `GET /api/v1/manual`, `/manual/chapter` és `/manual/search` végpont a
  bejelentkezett felhasználóknak és az API-tokeneknek adja vissza a súgó
  tartalomjegyzékét, fejezeteit és teljes szöveges keresését.
- Az incidensek új `internal` mezője alapból hamis. A belső incidens egyetlen
  nyilvános státuszoldalon, hírcsatornában, összesítőben és jelvényen sem
  jelenik meg, és nem kapcsolható státuszoldalhoz: ha a kérés mindkettőt
  beállítja, a válasz 422, a hiba a `status_page_ids` mezőnél jelenik meg.
- A `PUT /api/v1/me/password` a bejelentkezett felhasználó jelszavát
  módosítja, a `GET /api/v1/me/sessions` átlátszatlan azonosítóval sorolja fel a
  bejelentkezéseit, a `POST /api/v1/me/sessions/sign-out-others` pedig minden
  más bejelentkezését megszünteti. Mindhárom 403-mal utasítja el az
  API-tokeneket; a jelenlegi jelszót ellenőrző kettő percenként 5 próbálkozást
  enged. Mindkét művelet bekerül az eseménynaplóba
  (`auth.password_changed`, `auth.other_sessions_signed_out`).
- A `DELETE /api/v1/me/sessions/{id}` a bejelentkezések listájában kapott
  azonosító alapján egy másik bejelentkezést szüntet meg. Nem kér jelszót, és
  percenként 10 hívást enged; a jelenlegi bejelentkezésre 422 a válasz (a hiba
  az `id` mezőnél jelenik meg), ismeretlen azonosítóra 404, API-tokenre 403.
  A többi bejelentkezés megszüntetéséhez hasonlóan új remember tokent állít
  be, és bekerül az eseménynaplóba (`auth.session_signed_out`).

## [1.2.0] - 2026-11-09

Bármilyen változásra élőben frissülő csoportsávok, színek nélkül is jól
olvasható kiesési napok a státuszoldalon, és saját címkék a Docker-image-en.

### Admin felület

- A csoport ellenőrzési sávja akkor is élőben frissül, ha a csoportot nem egy
  ellenőrzés, hanem egy változás értékeli újra: egy tag szüneteltetése,
  folytatása, áthelyezése, törlése vagy hozzáadása, a csoport szerkesztése,
  illetve egy karbantartási ablak kezdete vagy vége.
- A monitor ellenőrzési sávja alatti skála a ténylegesen megjelenített
  ellenőrzéseket számolja, nem mindig 50-et ír ki.

### Nyilvános státuszoldal

- A súlyos kiesést jelző napok a piros szín mellett sraffozást is kapnak, mint
  az admin felületen a leállt ellenőrzések, így színek nélkül is
  felismerhetők.

### Docker-image

- Az image címkéi az IntraWatch saját commitját, építési idejét és
  projekt-URL-jét adják meg, nem a FrankenPHP alapimage-től örökölt értékeket.

## [1.1.1] - 2026-11-09

Javítások az 1.1.0-s megújításhoz.

### Admin felület

- A natív dátumválasztók követik a világos vagy sötét témát, a naptárikon is
  a témához igazodik.
- A válaszidő-diagram időtengelye a felület nyelvét és a felhasználó időzónáját követi
  a rögzített amerikai formátum helyett. A dátum az első osztásnál és ott
  jelenik meg, ahol a nap váltik.
- A csoport ellenőrzési sávja mostantól élőben követi a kiértékeléseket. Ha egy
  csoportot még nem értékelt ki a rendszer, ezt ki is írja, üres helyek
  helyett.

### Nyilvános státuszoldal

- A napi sávok követik a sötét témát, és az admin felület színpalettáját
  használják; a karbantartás ibolyaszínű, ahogy az admin felületen is.

## [1.1.0] - 2026-11-08

Megújult admin felület és nyilvános státuszoldal.

### Admin felület

- Oldalsáv a munkaterület-váltóval, a navigációval és a fiókmenüvel; kis
  képernyőn felső sáv.
- Széles képernyőn a monitorok a lista mellett nyílnak meg (lista–részletek
  nézet). Minden sor mutatja a monitor állapotjelét, a válaszidőt vagy az
  állapotot, azt, hogy mióta tart, valamint a legutóbbi 40 ellenőrzés sávját.
  A darabszámot is mutató állapotcímkék szűrik a listát; a ritkábban használt
  szűrők a „További szűrők”, a tömeges műveletek a „Kijelölés” mögött
  találhatók.
- Ha nincs megnyitott monitor, egy áttekintés állapotonként megszámolja a
  monitorokat, és felsorolja a figyelmet igénylőket.
- A monitor részletező oldala az állapottal és annak időtartamával kezdődik,
  ezt követi a legutóbbi 50 ellenőrzés sávja, a rendelkezésre állási adatok és
  a válaszidő-diagram.
- Egységes oldalminták: szakaszokra bontott űrlapok, panelen elhelyezett
  táblázatok, szűrőgombok.
- Barlow betűtípus, új világos és sötét színpaletta, valamint a piros szín
  mellett sraffozott leállt állapotok, így színek nélkül is felismerhetők.
- Az IntraWatch pulzusjele mint logó, favicon és alkalmazásikon.

### Nyilvános státuszoldal

- Saját szerverről kiszolgált Barlow betűtípusok és az admin felülettel azonos
  színpaletta.
- Az összesített állapot állapotjellel ellátott címsor lett a színes sávon
  megjelenő fehér szöveg helyett; az állapotszövegek színei világos és sötét
  témában is megfelelő kontrasztot adnak.
- Ha az oldal nem ad meg saját favicont, alapértelmezésként az IntraWatch jele
  jelenik meg.

### API

- A `GET /workspaces/{workspace}/monitors` elfogad egy opcionális `beats`
  paramétert (1–50), és ilyenkor minden monitor legutóbbi ellenőrzéseit is
  visszaadja `recent_beats` néven.

### Biztonság

- A státuszoldal Content Security Policy-ja engedi az azonos originről érkező
  betűtípusokat és képeket (`font-src 'self'`, `img-src 'self' https: data:`).

## [1.0.0] - 2026-11-08

Az első kiadás: ingyenes, saját szerveren futtatható uptime-monitor és
státuszoldal, egyetlen Docker-image-ként, az összes állapottal egyetlen
kötetben.

### Platform

- Egyetlen image (FrankenPHP, PHP 8.5) `linux/amd64` és `linux/arm64`
  platformra; a webszerver, a queue worker-ek, az ellenőrző worker-ek, az
  ütemező és a websocket-szerver egyetlen supervisor alatt fut. Ha valamelyik
  program nem tartható életben, a konténer kilép, és az újraindítási szabály
  lecseréli.
- Alapértelmezésként SQLite; MySQL 8.4 és PostgreSQL 16 a `DB_*`
  beállításokkal.
- Az alkalmazáskulcs és a websocket-hitelesítő adatok az első indításkor
  jönnek létre, és a `/data` alatt maradnak meg. A konténer jogosultságok
  nélküli felhasználóként fut.
- Helyi, többarchitektúrás build (`scripts/build-image.sh`) és kiadási
  ellenőrzőlista (`docs/RELEASE.md`).

### Fiókok, munkaterületek és API

- Első indítási beállítás, munkamenetes bejelentkezés TOTP-alapú kétlépcsős
  azonosítással, jelszó-visszaállítás és helyreállítási parancsok.
- Munkaterületek tulajdonos, adminisztrátor, szerkesztő és megtekintő
  szerepkörrel.
- Területenkénti jogosultságokkal rendelkező API-tokenek; minden admin
  művelet elérhető a nyilvános `/api/v1` API-n, amelyet egy generált,
  a `/api/v1/openapi.json` címen kiszolgált OpenAPI-dokumentum ír le.
- Hibák `application/problem+json` formátumban, kurzoros lapozás a
  listavégpontokon, valamint eseménynapló.

### Monitorozás

- Monitortípusok: `http` (státuszkódok, kulcsszó, JSON-lekérdezés, fejlécek,
  átirányítások, basic és bearer hitelesítés, mTLS, proxy), `tcp`, `ping`
  (`NET_RAW` nélkül), `dns` (rekordok, elvárt értékek, változásészlelés), `tls`
  (lejárat, lánc, protokollok, titkosítási készletek, STARTTLS), `domain` (RDAP,
  WHOIS-tartalékkal), `push`, `cron` (ütemezés, indulási és befejezési
  jelentések, futási idő) és `group`.
- Ellenőrző worker-ek, folyamatok és konténerek közötti shardolással.
- Nyers eredmények, valamint percre, órára és napra összesített rollupok
  beállítható megőrzési idővel.
- Élő frissítések a beépített websocket-szerveren keresztül.

### Riasztások

- Értesítési csatornák: e-mail, webhook, Slack, Discord, Microsoft Teams,
  Telegram, ntfy, Gotify, Pushover, Matrix, Mattermost, Google Chat,
  PagerDuty, Opsgenie és Apprise.
- Leállási és helyreállási riasztások újrapróbálkozással és
  ingadozáscsillapítással, akadozási és lassú válaszidő miatti riasztások,
  emlékeztetők, tanúsítvány- és DNS-változási riasztások, tesztküldés, valamint
  riasztási előzmények a kézbesítés állapotával.

### Incidensek, karbantartás és státuszoldalak

- Incidensek frissítésekkel és hatásszintekkel.
- Egyszeri és ismétlődő karbantartási ablakok, amelyek előre láthatók.
- Szerveroldalon renderelt nyilvános státuszoldalak oldalankénti
  gyorsítótárral, szakaszokkal és csoportokkal, részleges állapottal, 1 és 365
  nap közötti rendelkezésre állási időablakokkal, napi sávokkal és opcionális
  24 órás válaszidő-görbével, badge-ekkel, RSS- és Atom-feeddel, JSON-összesítővel
  és egyedi domainekkel.

### Admin felület

- Vue egyoldalas alkalmazás az `/admin/` címen, amely kizárólag az `/api/v1`
  API-t használja: első indítási varázsló, bejelentkezés TOTP-vel,
  munkaterületek, monitorok, értesítések, incidensek, karbantartás,
  státuszoldal-szerkesztő és élő irányítópult; angol és magyar nyelven.

### Import és dokumentáció

- Import az Uptime Kuma 2.x és 1.23 verziójából: SQLite-fájlból, Kuma 1.x
  JSON-mentésből vagy élő MariaDB- vagy MySQL-adatbázisból. Átkerülnek a
  monitorok, az értesítési csatornák, a címkék, a státuszoldalak, az
  incidensek, a karbantartási ablakok és a rendelkezésre állási előzmények;
  minden futtatást elemzés (próbafutás) előz meg, a titkok pedig csak
  titkosítva tárolódnak. Az Uptime Kuma a saját szerzőinek projektje; az
  IntraWatch nem áll kapcsolatban vele.
- Benchmarkcsomag és mért eredmények a [docs/BENCHMARKS.md](docs/BENCHMARKS.md)
  fájlban, 5 000 monitorra és 300 státuszoldalra.
- Dokumentáció a [README](README.md)-ben.

### Biztonság

A kiadás előtti biztonsági átvizsgálásból eredő változások. A **teendő**
jelölésű pontok olyan viselkedést módosítanak, amelyre egy meglévő telepítés
támaszkodhat.

- **Teendő:** a tagokat meghívni kell, nem közvetlenül hozzáadni. A
  `POST .../members` `202`-vel válaszol, és e-mailben egyszer használható,
  7 napig érvényes linket küld, amelyet csak az adott címmel bejelentkezett
  felhasználó fogadhat el. A meghívókhoz működő `MAIL_*` beállítások kellenek
  (az alapértelmezett levelező csak naplóz); az `INVITATIONS_PER_HOUR`
  korlátozza a számukat. Tagot közvetlenül csak parancssorból lehet hozzáadni.
- **Teendő:** a `WORKSPACE_CREATORS` (alapértelmezés: `owners`) korlátozza,
  ki hozhat létre munkaterületet; API-tokennel ez soha nem lehetséges.
- **Teendő:** az egyedi státuszdomainek ki vannak kapcsolva, amíg a
  `STATUS_CUSTOM_DOMAINS` fel nem sorolja az engedélyezett hosztokat. A meglévő
  domainek továbbra is működnek; az admin felület csak olvasható módon mutatja
  őket, és az adminisztrátorok eltávolíthatják őket. Minden egyedi domain,
  akár publikált, akár nem, mostantól csak a saját státuszoldalát és az `/up`
  címet szolgálja ki, akkor is, ha az adatbázis nem érhető el.
- **Teendő:** a websocketek alapértelmezésként csak az `APP_URL` hosztját
  fogadják el; a felület minden további elérési hosztját vedd fel a
  `REVERB_ALLOWED_ORIGINS` listába, különben ott leállnak az élő frissítések.
- **Teendő:** a `CHECK_BLOCKED_NETWORKS` alapértelmezése mostantól üres, és a
  felhős metaadat-végpontok egy beépített listáját egészíti ki, amely a
  `169.254.170.2`, `169.254.170.23`, `fd20:ce::254` és `100.100.100.200` címet
  is lefedi. Ezek bármelyikének monitorozásához `CHECK_ALLOW_METADATA=1`
  szükséges. A proxyn át futó HTTP-monitorok mostantól a valódi célt és minden
  átirányítást is ellenőriznek a szabályzat szerint.
- **Teendő:** több gépes telepítésben minden gépen be kell állítani az
  `APP_KEY` és a `REVERB_*` értékeit (különben a konténer figyelmeztet). A
  közös adatbázisok migrációja gyorsítótár-zár alatt, egyszerre egy gépen fut.
- **Teendő:** a konténer – a `docker exec` paranccsal indított PHP-parancsokat
  is beleértve – 027-es umaskkal és root-tulajdonú alkalmazáskóddal fut; a
  `/data` tartalmát más uid alatt olvasó mentőeszközöknek az 1000-es csoport
  tagjainak kell lenniük. A példa compose-fájl a portot csak a `127.0.0.1`
  címen publikálja.
- Egy csatorna vagy monitor célpontjának módosításakor a tárolt titkait újra el
  kell küldeni, vagy el kell távolítani. A webhook-URL-ek, az ntfy-témák és az
  Apprise-konfigurációs kulcsok maszkolva jelennek meg azoknak a
  felhasználóknak, akik nem kezelhetik a csatornákat.
- A példány levelezőjét használó e-mail-csatornákat csak tulajdonosok és
  adminisztrátorok állíthatják be; a tesztküldések munkaterületenként is
  korlátozottak (percenként 30).
- Kuma-import: a JSON-mentések mérete korlátozott (`IMPORT_MAX_JSON_MB`,
  `IMPORT_MAX_JSON_ITEMS`), a feltöltési korlát figyelembe veszi a PHP
  korlátait, a virtuális táblát tartalmazó SQLite-fájlokat elutasítja, az
  összeomlott futtatásokat megszakítottként jelzi, a push tokenek ütközését
  már nem fedi fel (a `push_token_collision` helyett `push_token_regenerated`),
  a 32 karakternél rövidebb push tokeneket lecseréli (az Uptime Kuma saját
  tokenjei 32 karakteresek, és az `/api/push` aliason keresztül továbbra is
  működnek), a felhasználók által indított importok pedig elhagyják azokat az
  egyedi domaineket, amelyeket az engedélyezési lista nem fed le.
- A meghívólinkek a tokent az URL fragmentumában hordozzák
  (`/admin/invitations#token=…`), így az már nem kerül a hozzáférési
  naplókba; a régi, útvonalas formában kiküldött linkek továbbra is működnek. A
  munkaterület és a meghívást küldő felhasználó neve már nem csempészhet Markdownt (linkeket,
  kiemelést) a meghívó e-mailbe, amely mostantól angolul vagy magyarul megy ki
  (`locale`; az admin felület a saját nyelvét küldi).
- Az eseménynapló ugyanazokat a csatornabeállításokat maszkolja, mint a
  csatornavégpontok, így az `audit:read` már nem fedi fel a webhook-URL-eket,
  az ntfy-témákat és az Apprise-konfigurációs kulcsokat. (A monitorok
  eseménynapló-bejegyzései sosem tartalmaztak titkokat; ezt mostantól teszt is
  védi.)
- A monitorok minden tiltott IPv4-hálózat NAT64 (`64:ff9b::/96`) és 6to4
  (`2002::/16`) alakjától is el vannak zárva, a metaadat-végpontokat is
  beleértve.
- A monitor- és csatornatípus-végpontok közzéteszik a `destination_keys`
  mezőt.
- A jelszó-visszaállítás, akár e-mailben, akár parancssorból történik,
  minden munkamenetet kiléptet és minden API-tokent visszavon, és bekerül az
  eseménynaplóba; `X-Content-Type-Options: nosniff` minden válaszon; nincs
  `X-Powered-By` fejléc; a `STATUS_RATE_LIMIT` a nyilvános státuszoldal
  kéréskorlátját teszi beállíthatóvá.
- A `scripts/build-image.sh` elutasítja a build-kontextuson belüli `--out`
  értéket.

### Ismert korlátok

- Közös MySQL- vagy PostgreSQL-adatbázison a migráció közben váratlanul leállított gép
  akár egy órára is visszahagyja a migrációs zárat, és a többi gép addig vár
  rá. Ha egyik gép sem migrál éppen, a `php artisan cache:clear` feloldja (lásd
  a README több gépes telepítésről szóló részét).

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)
