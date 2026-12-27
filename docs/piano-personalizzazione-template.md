# Personalizzazione dei template di Cimaise

Documento di progetto basato sul confronto con il tag v1.5.2. Per le opzioni disponibili e le regole di aggiornamento consulto la [guida ad Aspetto](aspetto.md). I criteri di collaudo descrivono gli obiettivi e non costituiscono una certificazione di parità visiva con tutte le versioni storiche.

## Prima decisione per chi aggiorna

Propongo di conservare la selezione delle foto, l'ordine, la visibilità dei testi e la numerazione che il sito aveva prima dell'aggiornamento. Il nuovo stile si prova sui propri contenuti e si pubblica esplicitamente. Su un sito nuovo propongo copertine degli album come punto di partenza, indici decorativi disattivati e titoli al passaggio del mouse o al focus nelle griglie fotografiche. Negli indici testuali il titolo è il link principale e resta leggibile.

### Cosa ho verificato nel codice

| Area | Differenza o rischio | Criterio di accettazione |
|---|---|---|
| Home | In `v1.5.2` Masonry, Editorial, Justified, Slideshow, Split, Bento e Filmstrip usavano la selezione di immagini uniche. Ora `PageController` e `CacheWarmService` scelgono `albums` se manca `home.content_mode`. La chiave manca anche nel database locale. | Nella prova di aggiornamento confronto gli ID e l'ordine delle immagini a parità di contenuti e ordinamento. Per le selezioni casuali confronto il bacino, le esclusioni e i limiti. |
| Filmstrip | Prima il titolo compariva in hover e al focus. La numerazione ripartiva a ogni striscia. Ora la didascalia è sotto, il numero è progressivo e il nome dell'album ha precedenza sul titolo della foto. | Modalità precedente riproducibile, compresa la sorgente del testo. Possibilità di lasciare soltanto le foto. |
| Editorial, Bento, Justified | In precedenza avevano didascalie a comparsa. Editorial ora mostra il testo e l'indice sotto la foto. Bento dà maggiore visibilità al primo titolo. Justified mantiene la comparsa su desktop. | Stato iniziale specifico per template, anche per la prima tessera. |
| Archivio | In precedenza Contact Sheet mostrava la didascalia al passaggio del mouse. Alcuni modelli, fra cui Editorial Index e Panorama, avevano già un indice. Ora `_archive_entry.twig` emette un numero per ogni scheda, anche dove il CSS lo nasconde. | Impostazione indipendente per modello. Nessun numero o spazio residuo dopo filtri, riordino e paginazione. |
| Foto dell'album | `_series_photo.twig` genera indici in didascalia o sull'immagine. `_edition_preview.twig` e `_album_series.twig` hanno contatori propri. L'opzione PhotoSwipe già presente riguarda il lightbox. | Posso spegnere la numerazione delle foto e lasciare il contatore a schermo intero, o viceversa. |
| Salvataggio | `PagesController::saveHome` assegna valori predefiniti a diversi campi assenti. L'interfaccia distingue già i controlli Classic, Gallery e Masonry. | Se modifico soltanto Filmstrip, i parametri degli altri modelli rimangono identici, inclusi zero, falso e testo vuoto. |

## Esperienza in amministrazione

1. **Aspetto → Impostazioni comuni**. Inserire in alto il comando «Nascondi i numeri sulle foto in tutto il sito». Ha precedenza sulle eccezioni locali, senza cancellarle. Mostrare quali sezioni applicano il blocco e un collegamento alle eccezioni. Un secondo comando «Nascondi anche i contatori di navigazione» comprende slideshow, anteprime e lightbox. Date, EXIF, titoli contenenti cifre, numeri di pagina e quantità dei risultati restano indipendenti.
2. **Pagine → Home** e **Pagine → Gallerie**. Selezionare un modello per modificarne le opzioni senza attivarlo. Separare «Modifica aspetto», «Anteprima» e «Usa sul sito». Visualizzare un riepilogo delle differenze prima della pubblicazione. Portare ai filtri già esistenti con un link diretto.
3. **Template → Pagina album** e **Template → Disposizione foto**. Mostrare i due selettori affiancati e chiarire il loro effetto. Anteprima con lo stesso album al cambio del modello. Segnalare le pagine con composizione propria e i layout a blocchi pubblicati.
4. **Modifica album → Aspetto**. Partire da «Eredita». Esporre soltanto le eccezioni compatibili con quel modello. Mostrare la provenienza del valore effettivo e conservare il blocco del selettore pubblico.
5. **Anteprima reale**. Desktop, tablet e telefono, confronto prima/dopo, dati reali, test del focus e simulazione touch. Consentire annullamento, ripristino di un singolo valore, reset del solo modello e ritorno alla configurazione pubblicata prima della modifica. Nessun reset degli altri template.

### Controlli comuni

| Gruppo | Scelte |
|---|---|
| Titolo sulla foto o copertina | Eredita, sempre, solo hover e focus, nascosto. Sorgente distinta fra nome album, titolo foto e didascalia. Posizione sotto o sovrapposta, allineamento e massimo righe. |
| Dispositivi touch | Per hover e focus, mostrare il titolo sotto come scelta iniziale oppure nasconderlo su richiesta. Il primo tocco apre la destinazione. Su tastiera il focus deve restare riconoscibile. |
| Numerazione | Eredita, nessuna, progressivo, posizione sul totale. Dove pertinente, ripartenza per riga o gruppo. Gestire separatamente conteggio delle foto, anno, freccia, contatore di navigazione e contatore PhotoSwipe. |
| Spazi | Compatto, normale, ampio o personalizzato. Margini laterali, larghezza massima, padding sopra e sotto il titolo, distanza titolo–foto, distanza tra righe, colonne e didascalia. Valori per dispositivo con ereditarietà. |
| Immagini | Proporzioni originali o taglio definito per modello, posizione del ritaglio, trattamento al passaggio del mouse. Evitare ritagli forzati su fotografie verticali in modalità originale. |
| Testi e informazioni | Titolo della pagina, sottotitolo, descrizione, categoria, tag, data, luogo, quantità foto, freccia e link finale indipendenti. Non confondere il titolo della pagina con il titolo delle singole schede. |
| Movimento | Nessuno, manuale o automatico dove supportato. Durata, velocità, pausa e transizioni. Rispettare la preferenza di movimento ridotto e mantenere i controlli manuali. |

Se un elemento è nascosto, eliminare separatori, gradienti, spazi e colonne inutili. Evitare che riappaia come tooltip nativo. Conservare il nome accessibile del link e i testi alternativi pertinenti. Negli elenchi composti solo da testo, offrire una copertina cliccabile prima di consentire di nascondere l'unico titolo.

## Home

La sorgente dei contenuti è indipendente dallo stile. Separare copertine degli album, fotografie singole e comportamento storico. Rendere espliciti ordinamento, limite totale, limite per album, esclusioni e destinazione del clic. Applicare solo scelte compatibili con il modello. Il passaggio da un tema all'altro conserva le opzioni già salvate.

| Template | Opzioni specifiche da offrire |
|---|---|
| Classic | Altezza della parete, numero di corsie, direzione, velocità, pausa, limite per album, titolo e quantità sulle copertine. Conservare i controlli hero esistenti. |
| Modern | Posizione della navigazione, colonne, densità, intensità del movimento, titolo laterale o sulla foto, filtri per categoria. |
| Parallax | Intensità fino a zero, distanza tra immagini, altezza, alternanza, titolo e posizione sul totale separati. |
| Masonry | Conservare colonne, distanze orizzontali e verticali, larghezza e limite. Aggiungere titoli, posizione e margini esterni. |
| Snap | Scorrimento a scatti facoltativo, altezza, pannello testo, anno separato dal progressivo, comportamento su telefono. |
| Gallery | Direzione, altezza parete, ritmo, testo introduttivo, overlay a comparsa, visibilità del contatore. |
| Editorial | Proporzioni e frequenza delle immagini grandi, spazio tra blocchi, titolo a comparsa o sotto, indice e freccia indipendenti. |
| Justified | Altezza desiderata delle righe, distanza, trattamento dell'ultima riga, didascalia a comparsa. |
| Slideshow | Avvio automatico, intervallo, transizione, adattamento, titolo, indicatori, frecce e contatore separati. |
| Split | Larghezza e lato dell'anteprima, attivazione con focus o puntatore, miniature su telefono, indice e metadati. |
| Bento | Schema, dimensione del primo riquadro, distanza, taglio e possibilità di far seguire alla prima scheda le stesse regole degli altri titoli. |
| Filmstrip | Altezza delle stampe, immagini per striscia, distanza tra foto e strisce, quota visibile della successiva, barra di avanzamento, frecce, titolo e numerazione. Offrire anche l'aspetto storico con bordi e perforazioni. |

**Primo caso da consegnare.** In Filmstrip scelgo «Solo hover e focus», «Sotto su touch», «Numerazione disattivata» e «Spazi ampi». Salvo e passo a Masonry. Tornando a Filmstrip ritrovo le impostazioni. Il titolo appare soltanto sull'immagine interessata, senza spostare la riga. Posso disattivare anche i titoli. Le frecce continuano a funzionare.

## Archivio Gallerie

L'archivio elenca album. Deve mantenere filtri, ordinamento, URL, paginazione e protezioni. Usare gli stessi valori nel primo rendering e nei risultati caricati via JavaScript.

| Template | Opzioni specifiche da offrire |
|---|---|
| Classic | Colonne, ritaglio, metadati della scheda, estratto, categorie e tag. |
| Editorial Index | Larghezza miniatura, altezza riga, indice, estratto e separatori. |
| Mosaic | Cadenza e dimensione delle copertine in evidenza, distanza, posizione del testo e intensità del fondo. |
| Filmstrip | Raggruppamento, quantità per gruppo, larghezza delle copertine, navigazione e trattamento dell'album singolo. |
| Split Showcase | Lato e dimensioni dell'anteprima, comportamento al focus, metadati nell'elenco e alternativa su telefono. |
| Contact Sheet | Densità, margini, sfondo, numerazione, didascalie a comparsa come nella versione precedente. |
| Chronicle | Raggruppamento per anno, origine e formato della data, estratto, copertina e linea di separazione. |
| Panorama | Altezza e ritaglio panoramico, posizione del titolo, overlay e indice. |
| Bento | Composizione dei riquadri, prima copertina in evidenza, spazi e testo. |
| Polaroid | Cornice, inclinazione fino a zero, ombra, testo sotto la foto e numerazione. |
| Index Minimal | Altezza riga, miniatura facoltativa, anno, quantità, separatori e freccia. |

## Pagina del singolo album

Il modello di pagina governa l'intestazione. Il layout delle fotografie governa la serie. Mantenere separati i due valori anche nelle anteprime. L'attrezzatura resta una tabella con icone, allineamento coerente e righe leggibili su mobile. Rispettare `show_equipment` e i campi personalizzati. Nessun gruppo di etichette che va a capo in ordine arbitrario.

| Template | Opzioni specifiche da offrire |
|---|---|
| Classic | Allineamento, ampiezza della descrizione, ordine di data, luogo e attrezzatura. |
| Hero | Altezza e ritaglio della copertina, contrasto, posizione del titolo, distanza dalla serie. |
| Magazine | Larghezza testo, apertura editoriale, spazi dei blocchi. Indicare il vincolo della composizione integrata. |
| Atlas Editorial | Proporzioni delle colonne, introduzione e posizione dei metadati. |
| Cover Rail | Dimensione e lato copertina, spazio tra copertina e testo, controlli dell'anteprima. |
| Minimal Album Page | Larghezza, allineamento, breadcrumb, condivisione e dettagli essenziali. |
| Panel Notes | Ordine delle sezioni, ampiezza e distanze delle note, separatori e posizione della tabella. |
| Quiet Stack | Ritmo verticale, larghezza di lettura, centratura e distanza dalla prima foto. |
| Signal Stack Album | Ritmo, indici, titoli e spazi della composizione propria. Mantenere distinto il confronto temporaneo dei layout. |
| Split Story | Lato immagine, proporzioni, ordine su mobile e comportamento del testo durante lo scorrimento. |

Se una copertina è già parte della serie, assegnarle una sola posizione nell'insieme navigabile. Verificare che non ricompaia come seconda foto nella pagina o nel lightbox. Un layout a blocchi pubblicato conserva la propria sequenza e il proprio blocco del selettore.

## Disposizione delle foto

Per tutti i modelli, distinguere titolo, didascalia, indice, pulsante di download e navigazione. Il pulsante di download è disponibile solo se l'album lo consente. Le preferenze di PhotoSwipe continuano a usare i valori già configurati.

| Template | Opzioni specifiche da offrire |
|---|---|
| Grid Classica | Colonne, distanze, proporzioni, didascalie sotto o sulla foto. |
| Masonry Portfolio | Colonne per dispositivo, larghezza, bilanciamento, distanze e legenda con numero indipendente. |
| Magazine Split | Dimensione e lato della foto principale, scorrimento, pausa, indice e didascalie. |
| Masonry Full | Margini fino a zero, colonne, distanze, proporzioni originali e testo a comparsa. |
| Grid Compatta | Dimensione minima e altezza celle, adattamento, densità e larghezza massima. |
| Grid Ampia | Schema delle immagini grandi, distanze, tooltip, didascalia e posizione sul totale. |
| Gallery Wall Scroll | Proporzioni orizzontali e verticali, divisori, colonne e frequenza delle foto larghe su mobile, contatore separato dalle frecce. |
| Caption Rail | Larghezza della fascia, sorgente del testo, numero e freccia. La fascia scompare se vuota. |
| Drift Scape | Ampiezza degli spazi, alternanza, frequenza dei grandi formati e overlay. |
| Edge Tiles | Colonne, distanza fino a zero, taglio e bordi. |
| Mono Grid | Proporzioni, densità, spazio, comportamento della didascalia. |
| Polaroid Gallery | Larghezza cornice, inclinazione, ombra, testo e numero indipendenti. |
| Prism Weave | Ritmo degli incastri, proporzioni, distanza e ordine lineare su telefono. |
| Quiet Masonry | Colonne, margini, distanze, didascalie facoltative e modalità solo foto. |
| Strip Grid | Altezza righe, alternanza, spazi, indice e testo a comparsa. |

## Resto del sito

- **Categorie, tag e ricerca** usano `_album_card.twig`. Condividere le opzioni delle schede con l'archivio e consentire eccezioni per sezione. Evitare di ripetere la categoria corrente su ogni copertina. Separare titolo, metadati, sottocategorie, quantità e paginazione.
- **Collezioni** hanno viste proprie. Gestire la copertina e il conteggio nell'indice, le didascalie e il lightbox nel dettaglio. Conservare permessi e ordine.
- **Lightbox e singola foto**. Contatore, titolo, didascalia ed EXIF indipendenti. Conservare navigazione, deep link, zoom, ritorno all'immagine e tasti di scelta rapida.
- **Navigazione e pagine informative**. Larghezza, margini verticali, breadcrumb, tipografia e larghezza di lettura condivisi. Conservare il sottomenu ancorato, l'accesso in fondo a destra e la barra admin. Tenere separati i contenuti legali dalle preferenze grafiche.
- **Album protetti, contenuti per adulti e demo**. Le opzioni grafiche non possono rimuovere un avviso obbligatorio, sbloccare una foto, rendere pubblici metadati protetti, abilitare download vietati o permettere scritture all'utente demo.

## Implementazione e compatibilità

### Regole di salvataggio

- Usare un registro unico delle opzioni supportate per famiglia e identificatore stabile del template. Definire tipo, intervallo, default, dipendenze, valore storico e traduzioni. Riusare `HomeTemplates`, `GalleriesController::PAGE_TEMPLATES`, `TemplateService` e i metadati dei plugin. Non associare preferenze ai nomi tradotti o agli ID locali dei plugin.
- Conservare le chiavi esistenti in `settings`, il JSON di `templates.settings` e le scelte per album. Per le nuove opzioni propongo chiavi separate per famiglia e modello, per esempio `appearance.home.filmstrip` e `appearance.archive.filmstrip`. Usare un identificatore stabile dell'album per le sue eccezioni, con pulizia alla rimozione dell'album. Nessuna riscrittura dei file forniti dai plugin.
- Risolvere ogni campo dal più specifico al più generale. Prima applicare i vincoli di accesso e i blocchi espliciti del sito, poi eccezione album, modello, famiglia, impostazione comune, profilo storico o iniziale. Una preferenza storica esplicita vale come impostazione del relativo livello. Mostrare il valore effettivo in amministrazione.
- Modificare soltanto i campi inviati e validati. Usare un indicatore di presenza per le checkbox. Distinguere assente, ereditato, falso, zero e stringa vuota. Conservare le chiavi sconosciute. Se un plugin manca, usare un fallback temporaneo e mantenere la scelta per la riattivazione.
- Un plugin esterno può disegnare i propri numeri dentro markup arbitrario. Esporre un contratto di integrazione e indicare i controlli supportati. Evitare sostituzioni sul testo HTML che potrebbero alterare date, nomi, EXIF o contenuti dell'autore.

### Aggiornamento

1. Prima di cambiare il rendering, produrre un campione di riferimento dalla versione originale, con configurazioni reali anonimizzate e fixture deterministiche. Distinguere installazione nuova, aggiornamento da release nota e provenienza incerta. Non dedurre la versione dal solo parametro mancante.
2. Per le installazioni nuove inizializzare esplicitamente il profilo nel percorso di installazione. Per quelle esistenti senza profilo conservare il comportamento storico anche se il primo accesso avviene prima della migrazione. Rispettare sempre una scelta già salvata. Se la provenienza è incerta, mostrare il confronto e consentire una scelta esplicita senza sovrascrivere valori.
3. Preparare migration idempotenti MySQL e SQLite per la prossima versione effettivamente distribuita. Coordinare la numerazione con la migration del token GitHub già presente. Non modificare uno script che risulta già eseguito. Allineare installazione pulita, updater ZIP, aggiornamento manuale e avvio Docker con volume esistente.
4. Verificare che un secondo avvio non ricalcoli i valori. Conservare la configurazione precedente al cambio di stile e offrire il ripristino. Provare il ritorno alla versione precedente su una copia prima della distribuzione.
5. Confrontare schermate, scelte salvate e contenuti. Per temi o CSS di terzi mantenere le classi e i punti di estensione compatibili dove possibile. Elencare le eccezioni documentate e tenere disponibile la resa precedente quando i soli parametri non bastano.

### Rendering e cache

- Risolvere le preferenze una volta per richiesta e condividerle tra pagina, frammenti AJAX, caricamento progressivo, anteprime e preriscaldamento cache. Leggere le opzioni in gruppo, evitando query per foto.
- Applicare le regole in Twig, CSS e JavaScript. In particolare verificare `_archive_entry.twig`, `_series_photo.twig`, `_album_series.twig`, `_edition_preview.twig`, le home e le viste dei plugin. Rendere facoltativi i riferimenti ai contatori in `resources/js/album-series.js` prima di rimuovere i nodi. Controllare anche le strutture CSS che usano la prima colonna per il numero.
- Usare le dimensioni effettive per `sizes`, conservare le proporzioni riservate, caricare subito la foto principale e differire le altre. Evitare una seconda copia dell'immagine per il rollover. Confrontare richieste, byte, LCP e CLS a parità di dispositivo e immagini.
- Invalidare solo le pagine coinvolte, includendo HTML, dati e varianti delle cache. Una bozza deve essere privata e separata dalla cache pubblica. Il primo accesso dopo la pubblicazione deve già mostrare il cambiamento.
- Preservare URL, template personalizzati, selettore consentito, blocco da admin, filtri e anteprime autorizzate. Nessun parametro pubblico deve aggirare `allow_template_switch`, i vincoli del modello o un layout pubblicato a blocchi.

## Ordine di consegna

| Fase | Lavoro | Prova per procedere |
|---|---|---|
| P0 · Compatibilità | Riferimenti delle release, inventario dei valori, salvataggi parziali e profili distinti. | Stessi dati e contenuti dopo aggiornamento e secondo avvio. Nessun reset al cambio template. |
| P1 · Numeri e titoli | Comando globale, controlli per modello, hover e focus, touch, Studio Sessions e Filmstrip come primi casi. | Nessun indice visibile quando escluso su tutte le superfici gestite. Frecce, didascalie e lightbox funzionano anche senza contatori. |
| P2 · Home | Tutti i modelli, anteprima su dati reali, sorgenti e spazi responsive. | Cambio modello, ritorno, ricaricamento e cache calda conservano le scelte. |
| P3 · Archivio e schede | Gallerie, categorie, tag, ricerca e collezioni. | Filtri, ordinamento, paginazione e vista mobile rispettano le stesse impostazioni. |
| P4 · Album e foto | Intestazioni, griglie, blocchi, plugin e lightbox. | Confronto delle intestazioni con Quiet Masonry, prova di ogni layout compatibile, nessun duplicato e blocco rispettato. |
| P5 · Distribuzione | Ripristino, prove ZIP e Docker, traduzioni IT/EN/FR, documentazione e note di rilascio. | Report delle differenze, test falliti o saltati esplicitati e risolti prima del rilascio. |

### Collaudo minimo proposto

- Installazioni pulite, copie da `v1.5.2`, `v1.5.0` e `v1.4.23`, installazione senza cronologia affidabile e copia di sviluppo con valori espliciti. Eseguire i test di migrazione su MySQL e SQLite. Conservare gli originali e usare volumi separati per i test.
- Ogni modello in Chrome e WebKit, con tastiera, mouse e touch. Verificare schermi da 320, 390, 768, 1024 e 1440 px, tema chiaro e scuro, movimento ridotto, titoli lunghi, testi mancanti, album con zero, una e molte immagini.
- Controllare tutte le combinazioni consentite con test automatici. Per le combinazioni bloccate verificare anche URL diretti e API. Controllare l'ordine degli ID delle foto uniche, la corrispondenza tra foto aperta e posizione nel lightbox e l'assenza di doppioni dopo ogni cambio.
- Ripetere dopo salvataggio, ripristino, nuovo login, cambio lingua, aggiornamento della cache e riattivazione plugin. Usare screenshot di riferimento per confrontare i modelli storici con gli stessi dati. Registrare e motivare ogni differenza visiva accettata.
