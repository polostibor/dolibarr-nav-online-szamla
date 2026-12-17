# Dolibarr egyedi modulok – NAV Online Számla / Dolibarr custom modules – NAV Online Invoice

[Magyar](#magyar) · [English](#english)

---

## Magyar

Ez a tároló a Dolibarr `htdocs/custom` mappájának tartalma. Három modult tartalmaz:

| Modul | Mappa | Leírás |
|---|---|---|
| **NavOnline** (500120) | `navonline/` | NAV Online Számla 3.0 adatszolgáltatás: számla-XML előállítása és XSD-ellenőrzése, beküldés és státuszlekérdezés, bejövő számlák lekérdezése, MNB-árfolyamok, VIES/OSS, magyar PDF-sablonok (számla, ajánlat, rendelés, díjbekérő, szállítólevél, bevételezés stb.). |
| **Mentes** (500121) | `mentes/` | Kijelentkezéskor elindít egy Windows ütemezett feladatot (alapból `Dolibarr mentes`), amely a biztonsági mentést végzi. |
| **Webshop összekötő** (500123) | `webshopsync/` | PrestaShop webshop ↔ Dolibarr: rendelések, bizonylatok, készlet és árak a bolti `dolisync` modulon keresztül (fejlesztés alatt). |

### Követelmények

- Dolibarr 19 vagy újabb (a fejlesztés 24.0-n történt)
- PHP 8.1 vagy újabb, `curl`, `openssl`, `dom`, `libxml` és `mbstring` kiterjesztéssel
- Composer
- A NAV Online Számla rendszerben regisztrált **technikai felhasználó** (teszt- és/vagy éles környezetben)
- A NAV 3.0 XSD sémák (`invoiceData.xsd`, `invoiceBase.xsd`, az OSA 3.0 csomagból)
- A Mentes modulhoz: Windows-szerver, engedélyezett `exec()` és egy létrehozott ütemezett feladat

### Telepítés

1. **Fájlok másolása.** Klónozd a tárolót, és másold (vagy linkeld) a `navonline/` és `mentes/` mappát a Dolibarr `htdocs/custom/` mappájába:

   ```bash
   git clone https://github.com/polostibor/dolibarr-nav-online-szamla.git
   cp -r dolibarr-nav-online-szamla/navonline dolibarr-nav-online-szamla/mentes /utvonal/dolibarr/htdocs/custom/
   ```

2. **A custom mappa engedélyezése.** A `htdocs/conf/conf.php` fájlban legyen beállítva:

   ```php
   $dolibarr_main_url_root_alt = '/custom';
   $dolibarr_main_document_root_alt = '/utvonal/dolibarr/htdocs/custom';
   ```

3. **Függőségek telepítése** (a `vendor/` mappa nincs a tárolóban):

   ```bash
   cd htdocs/custom/navonline
   composer install --no-dev
   ```

4. **NAV-hozzáférés beállítása.** A `navonline/config/` mappában másold le a mintafájlt, és töltsd ki kézzel a technikai felhasználó adataival (felhasználónév, jelszó, adószám első 8 jegye, aláírókulcs, cserekulcs):

   ```bash
   cp config/credentials.php.example      config/credentials.php        # tesztkörnyezet
   cp config/credentials.prod.php.example config/credentials.prod.php   # éles környezet (csak ha kell)
   ```

   Ezek a fájlok a `.gitignore`-ban szerepelnek: **soha ne commitold őket**, és tartalmukat ne másold chatbe, jegybe vagy naplóba. Webszerveren korlátozd az olvasási jogot a webszerver felhasználójára.

5. **XSD sémák.** Töltsd le a NAV OSA 3.0 sémákat, és add meg a mappájukat a modul beállításainál (`NAVONLINE_XSD_DIR`).

6. **Modulok bekapcsolása.** *Beállítás → Modulok/Alkalmazások*: kapcsold be a **NavOnline** (és szükség esetén a **Mentes**) modult. A bekapcsolás létrehozza az adatbázistáblákat (`sql/` mappa) és az ütemezett feladatokat.

7. **Modulbeállítások** (*NavOnline → Beállítás*): szoftveradatok (softwareId, név, verzió, fejlesztő), számla megjelenési formája, pénzforgalmi elszámolás, kisadózó, XSD-mappa, riasztási e-mail címek, környezet (teszt / éles), próbaüzem (dry-run). Ugyanitt kipróbálható a kapcsolat és a riasztó e-mail.
   - Devizás számla jóváhagyásakor a modul a teljesítés napján érvényes MNB-árfolyamot állítja be (Áfa tv. 80. §; közösségen belüli értékesítésnél a számla keltéét). Kikapcsolás: `NAVONLINE_RATE_AT_TAX_POINT = 0` (*Beállítás → Egyéb beállítások*).
   - Adószám nélküli, nem ÁFA-alany belföldi szervezetnél a partner lapján jelöld be a **Nem ÁFA-alany (adószám nélküli szervezet)** mezőt.

8. **Ütemezett feladatok** (*Beállítás → Ütemezett feladatok*):
   - `NavOnlineSendQueue` – beküldési sor feldolgozása 5 percenként (alapból kikapcsolva),
   - `NavOnlineMnbRates` – napi MNB-árfolyamok (bekapcsolt `multicurrency` modul kell hozzá),
   - `NavOnlineInboundSync` – bejövő számlák napi listája (csak lekérdezés).

   A Dolibarr belső ütemezője helyett az operációs rendszer ütemezője is futtathatja őket:

   ```bash
   php htdocs/custom/navonline/scripts/navonline_cron.php
   ```

9. **Árfolyam-pontosság (ajánlott).** Ha devizás számlákat is kiállítasz, futtasd le kézzel a `navonline/sql/core_multicurrency_tx_precision.sql` szkriptet, így a `multicurrency_tx` oszlopok 12 tizedesjegyesek lesznek. Dolibarr-frissítés után ellenőrizd, és ha kell, futtasd újra.

10. **PDF-sablonok.** *Beállítás → Modulok → Számlák / Ajánlatok / Rendelések …* oldalon válaszd ki a magyar sablonokat (pl. `sponge_hu`, `cyan_hu`, `espadon_hu`).

11. **Mentes modul (opcionális).** Hozz létre egy Windows ütemezett feladatot a mentő szkripttel (alapnév: `Dolibarr mentes`; más név a `MENTES_TASK_NAME` állandóval adható meg), majd kapcsold be a modult. Kijelentkezéskor a modul a `schtasks /Run` paranccsal indítja a feladatot, a kijelentkezést nem lassítja.

### Bankkivonat importálása

*Bank → Bankkivonat importálása*: a bank havi kivonata (camt.053 XML) vagy a számlatörténet (XML) feltölthető. A bankszámlát a modul a fájlból ismeri fel, és ugyanaz a tétel akkor sem kerül be kétszer, ha mindkét fájlt beolvasod.

- A tételeket a modul a Dolibarrban már rögzített banki tételekkel párosítja: azonos összeg, ±10 nap, és ha egyértelmű, a partner bankszámlaszáma vagy a közleményben szereplő számlaszám alapján. A havi kivonat a párosított tételeket a kivonatszámmal egyeztetettnek is jelöli, és ellenőrzi a nyitó- és záróegyenleget.
- A párosítatlan tételeknél (bankköltség, kártyás vásárlás, saját számlák közötti átvezetés) a felkínált rögzítést tételenként te hagyod jóvá. Forintos számlán egyéb kifizetés vagy bevétel jön létre, devizás számlán sima banki tétel, mert a Dolibarr egyéb kifizetésének nincs pénzneme. Mindkettőhöz választható tranzakciókategória (*Bank → Tranzakciókategóriák*).
- *Kiegyenlítés különbözettel*: ha egy kimenő tétel legfeljebb 5%-kal tér el egy nyitott szállítói számla forintos hátralékától (például kártyás fizetés devizás számlára, amikor a bank a saját árfolyamán vált), a modul a számlát teljesen kiegyenlíti, és lezárja. A különbözetet egyéb kifizetésként (vagy bevételként) rögzíti, alapból „Bankköltség” kategóriával. Mindkét banki tételt a kivonattételhez köti. Csak forintos bankszámlán használható.

### Pénztár

A pénztárat a könyvelő vezeti. A Dolibarr pénztárszámláján (*NAVONLINE_CASH_BANK_ACCOUNT*) csak a készpénzes kiegyenlítések és a bank és pénztár közti átvezetések jelennek meg. A fizetési űrlapon a „Készpénz” fizetési mód magától a pénztárt választja ki. Ha egy pénztártétel miatt a pénztár egyenlege valamelyik nap végén negatív lesz (visszadátumozott kiadásnál egy későbbi nap is), a modul figyelmeztet. A rögzítést nem tiltja meg. A figyelmeztetés kiegyenlítéskor és egyéb kifizetéskor jelenik meg, a Bank menü oldalain pedig sávként is látszik (ez az átvezetésre is vonatkozik).

### Leltárív

A leltár kártyáján (*Termékek → Leltár*) három gomb nyitja meg a leltárívet PDF-ben. Raktáranként, cikkszám szerint listázza a tételeket, a végén üres sorokkal a listán nem szereplő, de megtalált tételeknek. Minden oldalon négy aláírási mező van (leltározó, ellenőr, anyagilag felelős, leltárvezető) és oldalszám.

- *Leltárív*: vak számlálóív, a nyilvántartott mennyiség nélkül, hogy ne befolyásolja a számlálót.
- *Leltárív nyilvántartással*: a nyilvántartás szerinti mennyiséggel.
- *Leltárív eredménnyel* (lezárt leltárnál): a felvett mennyiséggel és az eltéréssel, irattárba.

Alapból a nulla nyilvántartott és nulla felvett mennyiségű tételek kimaradnak. Az összes tételt az URL végére írt `&all=1` hozza be. Piszkozat leltárnál (még nincsenek sorai) a raktár mostani készletét listázza.

### Devizás szállítói számlák

Devizás szállítói számla tételének forintösszege a devizás tételösszeg és a számla árfolyamának szorzata, nem a forintra váltott egységár szorzata a mennyiséggel. Például 15 × 49,3427 EUR 368,97-es árfolyamon: 740,14 × 368,97 = 273 089,46 Ft, nem 273 089,64 Ft. Így a teljes devizás kifizetés pontosan a forintösszeget adja, és a számla lezárul. A NAV-ból rögzített bejövő számlák a szállító által bejelentett forintösszegeket kapják. Árfolyamuk a bruttó NAV-os összegekből számolódik.

### Adóhatósági ellenőrzési adatszolgáltatás

*Számlázás → Vevői számlák → Adóhatósági ellenőrzési adatszolgáltatás*. Ezt a funkciót a 23/2014. (VI. 30.) NGM rendelet 11/A. §-a írja elő, és csak adminisztrátor éri el.

- Minden vevői számla jóváhagyásakor a modul elmenti a számla kiállításkori adatait NAV Online Számla invoiceData 3.0 XML-ként, XSD-ellenőrzéssel és ellenőrzőösszeggel. Magánszemély vevőnél a név és a cím is benne van; a NAV-nak beküldött adatban nincs benne. OSS-számlánál a külföldi ÁFA-kulccsal menti. A proformáról nem készül mentés.
- Kiválasztás kétféleképpen lehetséges: a kibocsátás dátuma szerint, vagy sorozat és számlasorszám-tartomány szerint. Mindkét végpont beletartozik. Letöltés előtt előnézet mutatja a darabszámot, az összegeket és az állapotokat, valamint a sorszám-hézagokat.
- A letöltött ZIP számlánként egy XML-t tartalmaz, továbbá a `jegyzek.xml` és a `jegyzek.csv` jegyzéket, és ha van mit jelezni, egy `hibalista.txt`-t. Ha egy számla adata hibás vagy hiányzik, vagy hézag van a sorszámokban, a csomag „HIANYOS” jelölést kap. A modul minden exportot naplóz. Az export nem küld adatot a NAV-nak.
- A funkció bevezetése előtt jóváhagyott számlákhoz a mentést a `php scripts/navonline_x01_backfill.php --run` paranccsal lehet pótolni. Ezek a mentések „nem kiállításkori” jelölést kapnak.

### Javasolt 0%-os áfakód külföldi vevőnek

A Dolibarr külföldi cégnek 0%-ot javasol kód nélkül, és az áfalista ilyenkor az első 0%-os kódot, az AAM-ot (alanyi adómentes) jelölné ki. Ez nálunk sosem helyes. A modul termék- és szabad sornál helyette ezt javasolja:

- **KBAET**: másik tagállambeli cégnek érvényes formátumú közösségi adószámmal.
- **EAM**: EU-n kívüli vevőnek (pl. Norvégia, Svájc).

Ez csak javaslat: a sorban más kód is választható, és a jóváhagyáskori ellenőrzések (VIES, az áru elhagyja-e az EU-t a szállítási cím szerint, csak termékre) változatlanok. Szolgáltatásnál, beszerzésnél és északír (XI) adószámú vevőnél nem javasol kódot; ott a kódot kézzel kell választani.

### Címzett és szállítási cím a bizonylatokon

A NavOnline PDF-sablonjai (ajánlat, rendelés-visszaigazolás, díjbekérő, számla, szállítólevél, beszállítói rendelés és ajánlatkérés) a címzett nevét és címét **mindig a partner adataiból** veszik. A kapcsolattartó, akár vevői, akár számlázási, akár szállítási szerepkörben van a bizonylaton, csak a nevét (a szállítólevélen a telefonszámát és az e-mail-címét is) teszi a partner neve alá. Saját címe a címzettnél nem jelenik meg.

Ha a bizonylat (a szállítólevélnél a forrásrendelés) szállítási kapcsolattartójának más a címe, mint a partneré, a címzett alatt külön **Szállítási cím** doboz jelenik meg a kapcsolattartó nevével és címével. A szállítási címet tehát szállítási kapcsolattartóként kell rögzíteni (a partner Kapcsolatok/Címek lapján, a partner alapértelmezett szerepköreivel vagy a bizonylaton). Többoldalas szállítólevélen a szállítási doboz miatti nagyobb fejlécköz a következő oldalakon is megmarad.

A Naturasoftból átvett, a partner címétől eltérő postázási címek (kapcsolattartó „Postázási cím (Naturasoft)” megjegyzéssel, 292 vevő és érdeklődő) alapértelmezett **Szállítás** szerepet kaptak ajánlatra, rendelésre és számlára (2026-12-17), így a Dolibarr az új bizonylatra magától ráteszi őket. Ha a kapcsolattartó neve a cégnév, a dobozban nem ismétlődik. Másik bizonylatból (ajánlatból, rendelésből) készült rendelés és számla a forrásbizonylat szállítási kapcsolattartóját örökli; az alapértelmezett szállítási kapcsolattartó nem kerül mellé, és ott sem jelenik meg, ahol a forráson szándékosan nem volt. Webshopos rendelésen mindig a bolti szállítási cím számít. A szállítási kapcsolattartó országa a NAV-modulban az áru rendeltetési országa is.

### Önköltség mennyiségi beszállítói ársávval

Ha egy terméknek több beszállítói ára van mennyiség szerint (pl. 1 db és 10 db), az ajánlat, a rendelés és a számla sorának önköltsége a sor mennyiségére érvényes legkisebb beszállítói ár lesz: 1 db-nál az 1 db-os, 10 db-tól a 10 db-os ár. A Dolibarr űrlapja mennyiségtől függetlenül mindig a legkisebb árat javasolja; a modul ezt mentéskor és mennyiségváltáskor igazítja. A kézzel beírt önköltség, az önköltségi ár és az átlagár marad.

### Export kilépési igazolások

*Számlázás → Vevői számlák → Export kilépési igazolások*: az exportszámlák (EAM, Áfa tv. 98. §) listája a 90 napos határidővel. A számla *Kiviteli MRN* és *Kilépés dátuma* mezője itt vagy a számlán rögzíthető.

- *EU-ellenőrzés*: a sorban és a számlakártyán lévő gomb lekérdezi az MRN állapotát az Európai Bizottság MRN-nyomkövetőjéből. Az állapottáblát és a kilépés országát, dátumát mutatja. Ha minden MRN kilépett, egy gombbal be lehet írni a kilépés dátumát; magától nem írja be.
- Tájékoztató adat, nem a kilépés igazolása. Az EU kb. 100 nappal az utolsó üzenet után törli. Csak gombnyomásra kérdez, kattintásonként egy számlát; az EU felé csak az MRN megy ki.

### Partneradatok a NAV-ból

Új partner rögzítésekor vagy szerkesztésekor a magyar adószám beírása után a modul lekérdezi a NAV Online Számla rendszerét (queryTaxpayer, csak olvasó lekérdezés), és kitölti az üres mezőket: név (a NAV rövid neve), teljes név (alternatív név), teljes adószám, áfacsoport-azonosító, cím, irányítószám, város.

- Ha egy mező már ki van töltve, és a NAV mást ad, a modul nem írja felül: mellé írja a NAV-adatot egy „Átvétel” linkkel.
- Ha az adószám nem létezik, vagy a NAV szerint nem érvényes, ezt az adószám mező alatt jelzi.
- Környezet: `NAVONLINE_TAXPAYER_ENVIRONMENT` (alapból éles, a számlabeküldéstől független); kikapcsolás: `NAVONLINE_TAXPAYER_LOOKUP = 0`. Partner-létrehozási jog kell hozzá.

### EPR és termékdíj

*Beállítás → Modulok → NAV Online Számla → EPR / termékdíj*: díjkódok (EPR vagy termékdíj, KT-kód, díjtétel, mértékegység, érvényesség). A termékkártya *EPR* fülén kapcsolható be a díjkód a termékre, szorzóval (díjalap egységenként, pl. kg/db).

- A vevői számla jóváhagyásakor a modul számlasoronként rögzíti a díjat: díjalap = mennyiség × szorzó, díj = díjalap × a teljesítés napján érvényes díjtétel. Csak magyar belföldi értékesítésnél (magyar kiállító és vevő), számlánál, helyesbítőnél és jóváírónál; előlegszámlánál és pro formánál nem.
- A jóváíró az eredeti számla díjadatával számol, negatív díjalappal. Ha nincs érvényes díjtétel, a sor kimarad, és a modul figyelmeztet; a jóváhagyást ez nem akadályozza meg. Új díjtétel új sor az első napjától, így a korábbi számlák díja nem változik.
- A számlán (sponge_hu sablon) a díjköteles sor alatt és a végösszeg alatt külön blokkban látszik a díj. Tájékoztató adat: benne van az árban, a végösszeget nem változtatja.

### Vevői cikkszámok

A termékkártya *Vevői cikkszámok* fülén vevőnként megadható a vevő saját cikkszáma a termékhez. Ár nem tartozik hozzá: az ár továbbra is az árcsoportból (exportvevőnél az EUR-exportárból) jön.

- A vevőnek kiállított számlán (sponge_hu) és szállítólevélen (espadon_hu) a tétel alatt szürkén jelenik meg: „Vevői cikkszám: …”, angolul „Customer item no.”, németül „Kundenartikelnummer”.
- Vevőnként és termékenként egy cikkszám van; újbóli megadás felülírja. Szerkesztéshez termék-létrehozási jog kell.

### Árcsoportok és fix euró exportár

A vevők árát az *Árcsoportok* vevői címke alcsoportjai adják. A modul aktiválásakor jönnek létre (magyar / angol / német névvel), az azonosítójuk a `NAVONLINE_PRICEGROUP_*` állandókban van. Egy vevő pontosan egy árcsoportban van:

| Árcsoport | Árszint | EUR bizonylaton |
|---|---|---|
| Listaár (B2C) | 1 | az árszint ára, átváltva |
| Üzleti partner | 2 | az árszint ára, átváltva |
| Viszonteladó | 3 | az árszint ára, átváltva |
| Export | 1 | vevői euróár, ennek hiányában a termék *Export ár (EUR)* értéke |

- Az új vevő a Listaár (B2C) csoportba kerül. Másik árcsoportba sorolva a régiből kikerül, és az árszintje a csoporté lesz; árcsoport nélkül maradva visszakerül a Listaár (B2C) csoportba.
- Az árszintet az árcsoport adja: az árazás mindig a csoport árszintjét használja, és ha a vevő árszintjét máshol (Árszint oldal) átírják, a vevőkártya figyelmeztetéssel visszaállítja.
- A termékkártya *Export ár (EUR)* mezője a fix nettó euróár: az Export csoportú vevő EUR pénznemű ajánlatán, rendelésén és számláján ez kerül a sorra, a sor forintértéke a bizonylat árfolyamán számolódik. Kézzel beírt eltérő árat nem ír felül.
- Ha az Export csoportú vevő EUR bizonylatára euróár nélküli termék (nem szolgáltatás) kerül, a modul figyelmeztet: a sorra ilyenkor a Listaár került, átváltva.
- Vevőnként eltérő euróár: a termékkártya *Vevői euróárak* fülén vevőnként megadható egy fix nettó euróár (megjegyzéssel, pl. mennyiség vagy ajánlat). A vevő EUR pénznemű bizonylatán ez kerül a sorra, árcsoporttól függetlenül; forintos bizonylaton nem érvényes.

### Raklapkedvezmény

A termékkártya *db/raklap* és *Raklapkedvezmény (%)* mezőjével megadható egy kedvezmény a teljes raklapnyi mennyiségtől. Ha egy ajánlat, rendelés vagy számla sorában a mennyiség eléri a db/raklap értéket, és a soron nincs kedvezmény, a modul beírja a raklapkedvezményt (minden árcsoportban).

- Kézzel megadott kedvezményt (és a vevő alapértelmezett kedvezményét) nem írja felül.
- Ha a sor mennyisége később egy raklap alá csökken, a raklapkedvezménnyel egyező kedvezményt leveszi.
- Fix euróárra (Export ár (EUR), vevői euróár) nem vonatkozik.
- A webshopból érkező megrendelésre és a belőle készült számlákra (forrás: `webshopsync`) sem vonatkozik: ott a bolt döntött a kedvezményről, és a sor úgy jön át, ahogy a boltban van.

### Webshop összekötő

A `webshopsync` modul a Dolibarr oldalán futtatja a webshop-kapcsolatot. Az ütemezett feladat (`WebshopSyncRun`, Beállítások → Ütemezett feladatok) 5 percenként fut, ennél sűrűbben nem, és egyszerre egy kérést küld a bolti `dolisync` modulnak.

- **Ütemezés:** a `WebshopSyncRun` feladatot ugyanaz a Windows-feladat futtatja, mint a NavOnline feladatait (`navonline/scripts/navonline_cron.php`, 5 percenként); a futtató a bekapcsolt `webshopsync` modul feladatait is elindítja, ha esedékesek.
- **Beállítás:** a végpont címe a modul beállítóoldalán van. A közös kulcs a `webshopsync/config/credentials.php` fájlban van: a `credentials.php.example` másolata, kézzel kell kitölteni, nem kerül gitbe. Ugyanez a kulcs kerül a bolti modulba. Helyben a `Saját tanúsítványkiadó (CA) fájl` mezőbe a Laragon tanúsítványa írható, így a HTTPS-ellenőrzés bekapcsolva maradhat.
- **Aláírás:** minden kérésben `X-Dolisync-Timestamp`, `X-Dolisync-Nonce` és `X-Dolisync-Signature` fejléc van. Az aláírás HMAC-SHA256 a kulccsal: `időbélyeg ⏎ nonce ⏎ METÓDUS ⏎ útvonal?lekérdezés ⏎ törzs`.
- **Futás:** zárral véd az egyidejű futás ellen, és ellenőrzi a kapcsolatot (`health`). Utána a bekapcsolt feladatok ebben a sorrendben futnak: vevőcsoportok, rendelések, állapotok, bizonylatok, készlet, árak.
- **Alapállapot:** minden feladat kikapcsolva, a próbafuttatás bekapcsolva (csak olvas és jelent). A *Futtatás most* gomb is tartja az 5 perces minimumot.
- **Kézi átvétel:** a modul *Kézi átvétel* lapján bolti rendelések vehetők át azonosító szerint (például a fordulónapkor még nyitott rendelések): előnézet (csak olvas), majd a kijelöltek átvétele megerősítéssel. A boltban már lezárt rendelésnél figyelmeztet, és nem jelöli ki magától. Ha egy kézzel átvett rendelést a fordulónap előtt fizettek ki, az előleget az előző rendszer számlázta: a Dolibarr-számla piszkozat marad a kézi előleglevonáshoz.
- **Vevőcsoportok:** a boltban módosult vevők árszintje (1 Listaár (B2C), 2 Üzleti partner, 3 Viszonteladó) a hozzájuk kötött Dolibarr-partner árcsoport-címkéje lesz (a bolt az adatgazda), a partner árszintjével együtt. Export címkés partnerhez nem nyúl, csak figyelmeztet.
- **Rendelések:** minden új webshoprendelés véglegesített vevői megrendelés lesz (partnerpárosítás vagy új partner, bruttó alapú sorok, a bolti kedvezmény-százalékkal). Hiba esetén a rendelés a következő futásnál újra próbálkozik. Devizás rendelés (EUR, RON, PLN, CZK) a bolti pénznemben és árakkal, a rendelés napi árfolyamon; a számla árfolyamát a NavOnline a teljesítés napjára állítja. Közösségen belüli (KBAET) vagy export (EAM) rendelésnél a fuvar- és utánvétdíj járulékos költségként terméksor a termékek kódjával (Áfa tv. 70. §). A befizetés a pénznem szerinti pénzforgalmi számlára megy (`WEBSHOPSYNC_BANK_<PÉNZNEM>`, Barion: `WEBSHOPSYNC_BANK_BARION_<PÉNZNEM>`).
- **Rendelésállapotok:** fizetésnél 100%-os előlegszámla (teljesítés: a pénz beérkezésének napja; ha a szállítás ugyanarra a napra esik, nincs előleg, csak egy számla). Szállításnál szállítólevél (GLS-csomagszámokkal, készletcsökkenéssel) és számla a megrendelésből, az előleg levonásával. Törlésnél lemondás, ha még nincs bizonylat. Jóváírás csak kézzel.
- **Bizonylatok:** a webshopos megrendelés előlegszámlája, számlája, jóváírása és szállítólevele PDF-ben a boltba kerül (ha hiányzik, a saját sablonjával elkészül), és a bolt küldi el e-mailben (szállítólevelet soha). Futásonként legfeljebb 5 bizonylat, hiba esetén a következő futás újrapróbálja.
- **Árak:** a három árszinten árazott termékek HUF nettó árai (Listaár, Üzleti partner, Viszonteladó) a boltba, csak a változottak (először mind). A 20%-nál nagyobb változás a beállítóoldalon jóváhagyásra vár (Geizhals), 50% felett megerősítéssel megy. Hibás sorrendű ár nem megy át.
- **Készlet:** a webshopos termékek eladható készlete (a kecskeméti raktár készlete mínusz a ki nem szállított, véglegesített megrendelések, egészre lefelé kerekítve) a boltba, csak a változottak, naponta egy teljes kör. Az utolsó hibátlanul átvett rendelés azonosítóját is küldi, a bolt az utána leadottakat még levonja. Csak a nyitó leltártól (`WEBSHOPSYNC_STOCK_FROM`, 2027-01-01).
- **Napló:** a modul *Napló* lapján, futásonként és feladatonként.

### Élesítés előtt

- Előbb a **tesztkörnyezetben** (`https://api-test.onlineszamla.nav.gov.hu/invoiceService/v3`) ellenőrizd a beküldést.
- A tesztkörnyezet `queryTaxpayer` válasza hibás ÁFA-kódokat adhat: ezeket ne másold át éles adatokba.
- Éles indulás előtt kapcsold be a próbaüzemet (dry-run), állítsd be az élesítés dátumát (`NAVONLINE_GOLIVE_DATE`), és csak ezután válts éles környezetre.
- Éles induláskor kapcsold be az `INVOICE_CAN_NEVER_BE_REMOVED` beállítást: kiállított számla nem törölhető, csak sztornózható. A próbaszámlákat előtte töröld.
- Az élesítés dátuma előtt vevői számla és jóváírás nem véglegesíthető (a piszkozat elmenthető). Így a próbaszámlák törlése után nem kerülhet be végleges sorszámú számla, amely csak a tesztkörnyezetbe ment. Ajánlat, megrendelés és szállítólevél addig is készíthető.

#### Go-live ellenőrző lista

Előkészítés (az élesítés előtt, egyszer):

- [ ] A próbaidőszak bizonylatainak, befizetéseinek, banki tételeinek és készletmozgásainak törlése (mentés után).
- [ ] `INVOICE_CAN_NEVER_BE_REMOVED` bekapcsolása, majd `php navonline/scripts/navonline_x01_backfill.php --info`: 0 számla pillanatkép nélkül.
- [ ] A pénzforgalmi számlák nyitó sora az élesítés napjára, 0 összeggel (a valós egyenleg az élesítés napján kerül be).
- [ ] Webshop: a bolti modul élesítése (kulcs, IP-engedélylista), kapcsolatpróba, az árak első köre (változatlan árak esetén mind „unchanged”), utána az automatikus árküldés.
- [ ] Webshop, **legkésőbb az élesítés előtti napon**: a boltban a dolisync beállítóoldalán az „átállás élesítve” kapcsoló bekapcsolva (fordulónap: az élesítés napja 00:00). A kapcsoló csak élesít, a hatás magától a fordulónapkor indul: a bolt fogad készletet, az előző rendszer szinkronja nem ír többé készletet, és csak a fordulónap előtti rendeléseket adja át. Ha csak az élesítés napján reggel kerülne be, addig a 00:00 után leadott rendelések is az előző rendszerbe mennének.

Az élesítés napján (`NAVONLINE_GOLIVE_DATE`):

- [ ] Nyitó leltár az élesítés napjával az előző rendszer előző napi készletérték-exportjából (mennyiség és egységár), utána a beszerzési árak ugyanebből. Az előző rendszerben bevételezett áru nem kerül be még egyszer.
- [ ] Minden pénzforgalmi számla valós nyitóegyenlege az élesítés napjára: bankszámlák a kivonatból, pénztár, és a Barion-egyenlegek pénznemenként a Barion felületéről.
- [ ] A NAV kimenő adatszolgáltatás átállítása éles környezetre (`NAVONLINE_ENVIRONMENT`), még az első számla előtt.
- [ ] Webshop: a Dolibarrban a többi feladat bekapcsolása (vevőcsoportok, rendelések, rendelésállapotok, bizonylatok, készlet).
- [ ] Az élesítés előtt leadott, de addig ki nem szállított rendelések: rendelésenként vagy kézi átvétel a Dolibarrba (onnan szállítják és számlázzák), vagy szállítás az előző rendszerből és levonás a nyitó leltárból. A készletküldés bekapcsolása előtt kell eldönteni.
- [ ] Az első bizonylat próbarendelésen menjen ki (levél, PDF-melléklet, letöltés a fiókban), csak utána a vevők rendelésein.
- [ ] Az előző rendszer számlaküldésének kikapcsolása (abban a rendszerben).
- [ ] Az első napokban a Webshop összekötő *Napló* lapjának és a NAV-beküldések állapotának figyelése.
- [ ] Az első készletküldés után a bolti készletnapló: a még át nem vett rendelések levonása csak az `orders_imported_up_to` utáni rendelésekre jusson.
- [ ] Később: az előző rendszer szinkronfeladatainak kikapcsolása, ha az előző rendszerben leadott rendelések lezárultak. A boltban a szinkronmodul bekapcsolva marad, mert a dolisync készletírása annak zárját használja.

---

## English

This repository holds the contents of Dolibarr's `htdocs/custom` folder. It contains three modules:

| Module | Folder | Description |
|---|---|---|
| **NavOnline** (500120) | `navonline/` | Hungarian NAV Online Invoice 3.0 reporting: builds the invoice XML and validates it against the XSD schemas, sends invoices and queries their status, queries inbound invoices, downloads MNB exchange rates, handles VIES/OSS, and provides Hungarian PDF templates (invoice, proposal, order, pro forma, delivery note, reception, etc.). |
| **Mentes** (500121) | `mentes/` | Starts a Windows scheduled task (default name `Dolibarr mentes`) at user logout to run the backup. |
| **Webshop connector** (500123) | `webshopsync/` | PrestaShop webshop ↔ Dolibarr: orders, documents, stock and prices through the shop's `dolisync` module (in development). |

### Requirements

- Dolibarr 19 or later (developed on 24.0)
- PHP 8.1 or later with the `curl`, `openssl`, `dom`, `libxml` and `mbstring` extensions
- Composer
- A **technical user** registered in NAV Online Invoice (test and/or production environment)
- The NAV 3.0 XSD schemas (`invoiceData.xsd`, `invoiceBase.xsd`, from the OSA 3.0 package)
- For Mentes: a Windows server, `exec()` enabled, and a scheduled task you have created

### Installation

1. **Copy the files.** Clone the repository and copy (or link) the `navonline/` and `mentes/` folders into Dolibarr's `htdocs/custom/` folder:

   ```bash
   git clone https://github.com/polostibor/dolibarr-nav-online-szamla.git
   cp -r dolibarr-nav-online-szamla/navonline dolibarr-nav-online-szamla/mentes /path/to/dolibarr/htdocs/custom/
   ```

2. **Enable the custom folder.** In `htdocs/conf/conf.php`, set:

   ```php
   $dolibarr_main_url_root_alt = '/custom';
   $dolibarr_main_document_root_alt = '/path/to/dolibarr/htdocs/custom';
   ```

3. **Install the dependencies.** The `vendor/` folder isn't in the repository, so run:

   ```bash
   cd htdocs/custom/navonline
   composer install --no-dev
   ```

4. **Set up NAV access.** In `navonline/config/`, copy the example file and fill it in by hand with the technical user's data: login, password, first 8 digits of the tax number, signing key and exchange key.

   ```bash
   cp config/credentials.php.example      config/credentials.php        # test environment
   cp config/credentials.prod.php.example config/credentials.prod.php   # production (only if needed)
   ```

   These files are listed in `.gitignore`. **Never commit them**, and never paste their contents into a chat, ticket or log. On the server, restrict read access to the web server user.

5. **XSD schemas.** Download the NAV OSA 3.0 schemas and set their folder in the module setup (`NAVONLINE_XSD_DIR`).

6. **Enable the modules.** In *Setup → Modules/Applications*, enable **NavOnline**, and **Mentes** if you need it. Enabling NavOnline creates its database tables (from the `sql/` folder) and its scheduled jobs.

7. **Configure the module** (*NavOnline → Setup*): software data (softwareId, name, version, developer), invoice appearance, cash accounting, small business (KATA), XSD folder, alert e-mail addresses, environment (test / production) and dry-run mode. You can also test the connection and the alert e-mail from this page.
   - When a foreign currency invoice is validated, the module sets the MNB rate valid on the date of supply (Áfa tv. 80. §; for an intra-Community supply, the rate of the invoice date). To turn this off, set `NAVONLINE_RATE_AT_TAX_POINT = 0` (*Setup → Other setup*).
   - For a domestic organisation that has no tax number and isn't a VAT subject, tick **Not a VAT subject (no tax number)** on the third party card.

8. **Scheduled jobs** (*Setup → Scheduled jobs*):
   - `NavOnlineSendQueue` processes the send queue every 5 minutes. It is disabled by default.
   - `NavOnlineMnbRates` downloads the daily MNB exchange rates. It requires the `multicurrency` module.
   - `NavOnlineInboundSync` refreshes the daily list of inbound invoices. It only queries NAV.

   The OS scheduler can run these jobs instead of Dolibarr's internal scheduler:

   ```bash
   php htdocs/custom/navonline/scripts/navonline_cron.php
   ```

9. **Exchange rate precision (recommended).** If you issue invoices in foreign currencies, run `navonline/sql/core_multicurrency_tx_precision.sql` by hand. It gives the `multicurrency_tx` columns 12 decimals. After a Dolibarr upgrade, check the columns and run it again if needed.

10. **PDF templates.** Under *Setup → Modules → Invoices / Proposals / Orders …*, select the Hungarian templates (e.g. `sponge_hu`, `cyan_hu`, `espadon_hu`).

11. **Mentes module (optional).** Create a Windows scheduled task that runs your backup script. Its default name is `Dolibarr mentes`; you can set a different name with the `MENTES_TASK_NAME` constant. Then enable the module. At logout, the module starts the task with `schtasks /Run`, so logging out doesn't take longer.

### Bank statement import

*Bank → Bank statement import*: you can upload the bank's monthly statement (camt.053 XML) or the account history (XML). The module recognises the bank account from the file. An entry is never imported twice, even if you import both files.

- The module pairs the entries with the bank lines already recorded in Dolibarr: same amount, within ±10 days, and when it's clear-cut, the partner's bank account number or the invoice number in the remittance text. A monthly statement also marks the paired entries as reconciled with the statement number, and it checks the opening and closing balances.
- For entries that can't be paired (bank charges, card purchases, transfers between your own accounts), the module offers a booking, and you approve each one.

### Tax authority audit export (adóhatósági ellenőrzési adatszolgáltatás)

*Billing → Customer invoices → Adóhatósági ellenőrzési adatszolgáltatás*. This function is required by 23/2014. (VI. 30.) NGM rendelet 11/A. § and keeps that prescribed name. Only administrators can use it.

- Whenever a customer invoice is validated, the module saves its data as issued, as NAV Online Invoice invoiceData 3.0 XML, with an XSD check and a checksum. For a private person customer, the name and address are included, although they are left out of the report sent to NAV. For OSS invoices, the foreign VAT rate is kept. Pro forma invoices aren't saved.
- You can select invoices by issue date, or by series and invoice number range. Both ends are included. Before you download, a preview shows the number of invoices, the totals, the status of each invoice and any gaps in the numbering.
- The ZIP contains one XML file per invoice, the manifests `jegyzek.xml` and `jegyzek.csv`, and a `hibalista.txt` if there is anything to report. If an invoice's data is missing or invalid, or the numbering has a gap, the package is marked "HIANYOS" (incomplete). Every export is logged, and nothing is sent to NAV.
- For invoices validated before this function existed, run `php scripts/navonline_x01_backfill.php --run` to save their data. These saves are marked "not at issue".

### Proposed 0% VAT code for a foreign customer

Dolibarr proposes a bare 0% to a foreign company, and the VAT list would then select the first 0% code, AAM (subject exemption), which is never right for us. For a product or free line the module proposes instead:

- **KBAET**: a company in another member state with a valid-format community VAT number.
- **EAM**: a customer outside the EU (e.g. Norway, Switzerland).

It is only a proposal: another code can be chosen on the line, and the checks at validation (VIES, whether the goods leave the EU by the shipping address, goods only) are unchanged. It proposes no code for services, purchases or a customer with a Northern Ireland (XI) VAT number; choose the code by hand there.

### Recipient and shipping address on documents

The NavOnline PDF templates always take the recipient's name and address **from the third party**. This applies to the proposal, order confirmation, proforma, invoice, shipment, supplier order and supplier proposal. A contact on the document, whether customer, billing or shipping, only adds its name under the partner's name; on the shipment it also adds the phone number and e-mail. The contact's own address is never printed as the recipient.

The shipping contact's address may differ from the partner's. The shipping contact is the document's own, or for a shipment the origin order's. In that case a separate **Delivery address** box under the recipient shows that contact's name and address. So record a delivery address as a shipping contact: on the partner's Contacts/Addresses tab, with the partner's default roles or on the document. On a multi-page shipment the larger header gap caused by the delivery box also stays on the later pages.

The postal addresses taken over from Naturasoft that differ from the partner's address (contacts with the note "Postázási cím (Naturasoft)", 292 customers and prospects) got the default **Shipping** role for proposals, orders and invoices (2026-12-17), so Dolibarr adds them to new documents by itself. When the contact's name is the company name, the box does not repeat it. An order or invoice made from another document (a proposal or an order) inherits the shipping contact of its source document; the default shipping contact is not added next to it, nor where the source had none on purpose. On a webshop order the shop's delivery address always counts. The shipping contact's country is also the goods' destination country in the NAV module.

### Cost price with quantity-based supplier prices

When a product has several supplier prices by quantity (e.g. 1 pc and 10 pcs), the cost price of a proposal, order or invoice line becomes the lowest supplier price valid for the line quantity: the 1-pc price for 1 pc, the 10-pcs price from 10 pcs. The Dolibarr line form always proposes the lowest price, whatever the quantity; the module corrects it when the line is saved and when its quantity changes. A typed cost price, the product cost price and the average price (PMP) are kept.

### Export exit proofs

*Billing → Customer invoices → Export kilépési igazolások*: the export invoices (EAM, Áfa tv. 98. §) with their 90-day deadline. You enter the invoice's *Kiviteli MRN* (export MRN) and *Kilépés dátuma* (date of exit) fields here or on the invoice.

- *EU-ellenőrzés* (EU check): the button in the row and on the invoice card queries the MRN status at the European Commission's MRN follow-up service. It shows the status table and the country and date of exit. If every MRN has exited, one button enters the date of exit; it's never entered automatically.
- This is information only, not the proof of exit. The EU removes the data about 100 days after the last message. It queries only when you click, one invoice per click, and sends only the MRN to the EU.

### Partner data from NAV

When you create or edit a partner, after you enter a Hungarian tax number the module queries NAV Online Számla (queryTaxpayer, read-only) and fills in the empty fields: name (NAV short name), full name (alias), full tax number, VAT group ID, address, postcode and town.

- If a field is already filled and NAV returns something different, the module doesn't overwrite it: it shows the NAV value next to the field with an "Átvétel" (take over) link.
- If the tax number doesn't exist or NAV reports it as invalid, a message appears under the tax number field.
- Environment: `NAVONLINE_TAXPAYER_ENVIRONMENT` (production by default, independent of invoice reporting); turn it off with `NAVONLINE_TAXPAYER_LOOKUP = 0`. Requires the right to create partners.

### EPR and product fee

*Setup → Modules → NAV Online Számla → EPR / termékdíj*: fee codes (EPR or product fee, KT code, rate, unit, validity). On the *EPR* tab of a product card you switch a code on for the product, with a factor (fee base per unit, e.g. kg per piece).

- When a customer invoice is validated, the module records the fee for each line: fee base = quantity × factor, fee = fee base × the rate valid on the date of supply. This applies only to Hungarian domestic sales (Hungarian seller and customer), on invoices, replacement invoices and credit notes; not on deposit or pro forma invoices.
- A credit note uses the fee data of its original invoice, with a negative fee base. If no rate is valid, the line is left out and the module warns, but the validation goes ahead. A new rate is a new row from its first day, so the fee on earlier invoices doesn't change.
- On the invoice (sponge_hu template), the fee is shown under the line and in a separate block below the totals. It is for information: it's included in the price and doesn't change the total.

### Customer item numbers

On the *Vevői cikkszámok* tab of a product card you enter the customer's own item number for the product, per customer. It has no price: the price still comes from the price group (for an export customer, from the EUR export price).

- On the customer's invoice (sponge_hu) and delivery note (espadon_hu) it is shown in grey under the line: "Vevői cikkszám: …", in English "Customer item no.", in German "Kundenartikelnummer".
- There is one item number per customer and product; entering it again overwrites it. Editing needs the right to create products.

### Price groups and fixed EUR export price

Customer prices come from the subtags of the *Árcsoportok* (price groups) customer tag. They are created when the module is activated (Hungarian / English / German names); their ids are in the `NAVONLINE_PRICEGROUP_*` constants. A customer is in exactly one price group:

| Price group | Price level | On a EUR document |
|---|---|---|
| Listaár (B2C) (list price) | 1 | the level price, converted |
| Üzleti partner (business partner) | 2 | the level price, converted |
| Viszonteladó (reseller) | 3 | the level price, converted |
| Export | 1 | the customer EUR price, else the product's *Export ár (EUR)* |

- A new customer goes into Listaár (B2C). Put into another price group it leaves the old one and gets the level of the group; left without a price group it goes back to Listaár (B2C).
- The price group sets the price level: pricing always uses the level of the group, and if the customer's level is changed elsewhere (price level page), the customer card sets it back with a warning.
- The *Export ár (EUR)* field of a product card is the fixed net EUR price: on a EUR proposal, order and invoice of an Export customer this price goes on the line; its HUF value is calculated at the document rate. A different price entered by hand is not overwritten.
- When a product without EUR price (not a service) goes on a EUR document of an Export customer, the module warns: the line then has the list price, converted.
- Customer-specific EUR price: on the *Vevői euróárak* tab of a product card you enter a fixed net EUR price per customer (with a note, e.g. quantity or quote). On the customer's EUR documents it goes on the line, whatever the price group; it does not apply to HUF documents.

### Pallet discount

The *db/raklap* (units per pallet) and *Raklapkedvezmény (%)* (pallet discount) fields of a product card set a discount from a full pallet. When the quantity of a proposal, order or invoice line reaches the units per pallet and the line has no discount, the module enters the pallet discount (in every price group).

- A discount entered by hand (and the customer's default discount) is not overwritten.
- When the line quantity later drops below a pallet, a discount equal to the pallet discount is removed.
- It does not apply to a fixed EUR price (Export ár (EUR), customer EUR price).
- It does not apply to an order from the webshop and the invoices made from it (source `webshopsync`) either: the shop already decided the discount, and the line comes over as it is in the shop.

### Webshop connector

The `webshopsync` module runs the webshop connection on the Dolibarr side. The scheduled job (`WebshopSyncRun`, Setup → Scheduled jobs) runs every 5 minutes, never more often, and sends one request at a time to the shop's `dolisync` module.

- **Scheduling:** the `WebshopSyncRun` job is run by the same Windows task as the NavOnline jobs (`navonline/scripts/navonline_cron.php`, every 5 minutes); the runner also starts the due jobs of the enabled `webshopsync` module.
- **Setup:** the endpoint address is on the module's setup page. The shared key is in `webshopsync/config/credentials.php`: a copy of `credentials.php.example`, filled in by hand and never committed. The same key goes into the shop module. Locally, the Laragon certificate can be set as *Own certificate authority (CA) file*, so HTTPS verification stays on.
- **Signature:** every request carries `X-Dolisync-Timestamp`, `X-Dolisync-Nonce` and `X-Dolisync-Signature`. The signature is HMAC-SHA256 with the key over `timestamp ⏎ nonce ⏎ METHOD ⏎ path?query ⏎ body`.
- **Run:** a lock prevents concurrent runs, and a connection check (`health`) comes first. Then the jobs that are switched on run in this order: customer groups, orders, order states, documents, stock, prices.
- **Default state:** every job is off and dry run is on (read and report only). *Run now* also keeps the 5-minute minimum.
- **Manual import:** on the module's *Manual import* tab shop orders can be imported by id (e.g. the orders still open at the cutover): preview (read only), then the ticked ones after confirmation. An order already closed in the shop gets a warning and is not ticked by default. If a manually imported order was paid before the cutover, the previous system invoiced the deposit: the Dolibarr invoice stays a draft for the manual deposit deduction.
- **Customer groups:** the price level of changed shop customers (1 list price (B2C), 2 business partner, 3 reseller) becomes the price group tag of the linked Dolibarr partner (the shop is the master), with the partner's price level. A partner tagged Export is left alone with a warning.
- **Orders:** every new webshop order becomes a validated customer order (partner matched or created, lines on gross basis, with the shop discount percent). A failed order is retried by the next run. A foreign-currency order (EUR, RON, PLN, CZK) keeps the shop currency and prices, at the rate of the order day; NavOnline sets the invoice rate to the tax point. On an intra-EU (KBAET) or export (EAM) order the shipping and COD fee are accessory costs: a product line with the goods' code (Áfa tv. 70. §). Payments go to the bank account of the currency (`WEBSHOPSYNC_BANK_<CUR>`, Barion: `WEBSHOPSYNC_BANK_BARION_<CUR>`).
- **Order states:** payment → 100% deposit invoice (tax point: the day the money arrived; shipped the same day → no deposit, one invoice). Shipping → delivery note (GLS parcel numbers, stock decrease) and the invoice from the order, deposit deducted. Cancel → order cancelled if no document exists yet. Credit notes by hand only.
- **Documents:** the deposit invoice, invoice, credit note and delivery note of a webshop order go to the shop as PDF (generated with their own template if missing), and the shop e-mails them (never the delivery note). At most 5 per run; an error is retried by the next run.
- **Prices:** HUF net prices (list, business partner, reseller) of the products priced on all three levels go to the shop, only the changed ones (all of them the first time). A change above 20% waits for approval on the setup page (Geizhals), above 50% it is sent with confirmation. A price in the wrong order is not sent.
- **Stock:** sellable stock of the webshop products (stock of the Kecskemét warehouse minus validated, not shipped orders, rounded down) goes to the shop, only the changed ones, plus one full round a day. The id of the last cleanly imported order goes with it; the shop still deducts the orders placed after it. Only from the opening inventory (`WEBSHOPSYNC_STOCK_FROM`, 2027-01-01).
- **Log:** on the module's *Log* tab, per run and per job.

### Before going live

- Test sending in the **test environment** first (`https://api-test.onlineszamla.nav.gov.hu/invoiceService/v3`).
- The test environment's `queryTaxpayer` may return wrong VAT codes. Don't copy them into production data.
- Before going live, turn on dry-run, set the go-live date (`NAVONLINE_GOLIVE_DATE`), and only then switch to production.
- When going live, turn on `INVOICE_CAN_NEVER_BE_REMOVED`: an issued invoice can't be deleted, only reversed with a credit note. Delete the test invoices before that.
- Before the go-live date no customer invoice or credit note can be validated (drafts can be saved). This keeps an invoice reported only to the test environment out of the numbering once the test invoices are deleted. Proposals, orders and shipments can be made meanwhile.

#### Go-live checklist

Preparation (once, before going live):

- [ ] Delete the trial documents, payments, bank lines and stock movements (after a backup).
- [ ] Turn on `INVOICE_CAN_NEVER_BE_REMOVED`, then `php navonline/scripts/navonline_x01_backfill.php --info`: 0 invoices without a snapshot.
- [ ] Opening line of every bank account on the go-live date, amount 0 (the real balance is entered on the go-live date).
- [ ] Webshop: shop module live (key, IP allowlist), connection test, first price round (all "unchanged" when the prices agree), then the automatic price push.
- [ ] Webshop, **at the latest the day before going live**: in the shop, the "cutover live" switch on the dolisync setup page switched on (cutover: the go-live date 00:00). The switch only arms it; the effect starts by itself at the cutover: the shop accepts the stock, the previous system's sync no longer writes stock and only hands over the orders placed before the cutover. Switched on only on the go-live morning, the orders placed after 00:00 would still go to the previous system.

On the go-live date (`NAVONLINE_GOLIVE_DATE`):

- [ ] Opening inventory dated the go-live date from the previous system's stock value export of the day before (quantity and unit cost), then the purchase prices from the same export. Goods received in the previous system are not received again.
- [ ] Real opening balance of every bank account on the go-live date: bank accounts from the statements, the cash desk, and the Barion balances per currency from the Barion interface.
- [ ] Switch NAV outgoing reporting to production (`NAVONLINE_ENVIRONMENT`) before the first invoice.
- [ ] Webshop: in Dolibarr switch on the other jobs (customer groups, orders, order states, documents, stock).
- [ ] Orders placed before going live but not shipped by then: per order either take it over into Dolibarr by hand (shipped and invoiced from there) or ship it from the previous system and deduct it from the opening inventory. Decide before switching on the stock push.
- [ ] Send the first document on a test order (e-mail, PDF attachment, download in the account), only then on customers' orders.
- [ ] Switch off the invoice e-mails of the previous system (in that system).
- [ ] In the first days, watch the Webshop connector's *Log* tab and the state of the NAV submissions.
- [ ] After the first stock push, check the shop's stock log: only the orders after `orders_imported_up_to` should be deducted as not yet imported.
- [ ] Later: switch off the previous system's sync tasks once the orders placed there are closed. The sync module stays enabled in the shop, because the dolisync stock writing uses its lock.
