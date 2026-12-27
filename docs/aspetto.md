# Aspetto dei template

In **Admin → Aspetto → Aspetto** scelgo il sito, una famiglia oppure un singolo modello. Posso aprire lo stesso editor da Home, Gallerie, Template e Modifica album. Le preferenze di un modello restano memorizzate quando passo a un altro.

## Foto senza numeri

In **Impostazioni comuni → Titoli e numeri** attivo **Nascondi i numeri sulle foto in tutto il sito**. Questo blocco prevale anche sui singoli album. Per nascondere le posizioni nelle barre di navigazione e nel lightbox uso il secondo interruttore. L’anno di scatto e il numero di foto di un album sono metadati indipendenti.

Per personalizzare un solo modello lascio disattivato il blocco comune e imposto la numerazione nel modello. Negli elenchi dove il nome è il collegamento principale, resta leggibile. I dati accessibili utilizzati da tastiera e lettori di schermo rimangono disponibili.

## Filmstrip

1. Scelgo **Home → Filmstrip**. In **Titoli e numeri** scelgo **Solo hover e focus**, imposto la visibilità su touch e disattivo la numerazione.
2. In **Spazi e misure** scelgo la spaziatura ampia e regolo le distanze. Passo da Desktop a Tablet e Mobile per intervenire sulle singole larghezze. Per lasciare più spazio alla foto disattivo le perforazioni nelle opzioni del modello.
3. Alterno **Pubblicato** e **Anteprima** per confrontare i due stati. Il collegamento alla vista estesa è privato, richiede la stessa sessione amministrativa e scade entro 30 minuti. L’editor conserva al massimo le ultime sei anteprime della sessione.
4. **Salva aspetto** applica i valori al modello. Se il modello è già attivo, la modifica è visibile sul sito. **Salva e attiva** cambia anche il modello predefinito.

## Stesso album, intestazioni diverse

Scelgo **Pagina album**, seleziono un album e imposto **Disposizione foto · Anteprima** su Quiet Masonry. Cambio intestazione mantenendo la stessa sequenza. Posso anche fare il confronto inverso, con un’intestazione fissa e diverse griglie. Il secondo selettore riguarda soltanto l’anteprima. Magazine e Signal Stack hanno una propria composizione. Un layout a blocchi pubblicato mantiene la precedenza e il selettore del visitatore continua a rispettare le autorizzazioni dell’album.

Con **Solo per questo album** salvo un’eccezione per l’album e il modello selezionati. Le intestazioni e le serie fotografiche hanno preferenze separate. L’attrezzatura resta soggetta alla visibilità impostata sull’album. Un’impostazione di aspetto non concede il download.

## Ereditarietà e ripristino

Il valore più specifico prevale. L’ordine è profilo iniziale, sito, famiglia, modello e infine album. I blocchi globali dei numeri e dei contatori hanno priorità. Per le misure il valore mobile ricade su quello tablet e poi su desktop. Il valore zero è esplicito, dove ammesso. Un campo vuoto torna a ereditare.

**Ripristina valori ereditati** toglie le personalizzazioni dell’ambito aperto. **Ripristina versione precedente** recupera l’ultimo insieme di valori sostituito nello stesso ambito. Non cambia la scelta del template attivo e non sostituisce un backup del sito. Una modifica inviata da una scheda con dati superati viene respinta. Ricarico l’editor prima di riprovare.

## Installazione e aggiornamento

Le installazioni nuove usano il profilo Contemporaneo. Per l’aggiornamento la migration 1.5.4 inserisce Compatibilità precedente se manca il profilo. Conserva le scelte esplicite, compresi i valori falsi e i limiti impostati a zero. Se manca anche la scelta dei contenuti della home, il profilo storico parte dalle fotografie, il profilo contemporaneo dalle copertine. Questo fallback non ricostruisce impostazioni che una vecchia installazione non ha mai registrato.

Le impostazioni sono nella tabella *settings*. La chiave *appearance.profile* contiene il profilo di installazione, *appearance.site* le preferenze comuni. Esempi di ambiti sono *appearance.home.filmstrip*, *appearance.photo.quiet-masonry* e *appearance.album.745.page.hero*. I backup usano il prefisso *appearance.previous.*. Il codice di aggiornamento applica gli script fino alla versione dichiarata dal pacchetto. Per distribuire questa migration occorre una versione di destinazione almeno pari a 1.5.4.

## Template esterni

Il catalogo comprende 12 home, 11 archivi, 10 intestazioni e 15 disposizioni fotografiche, inclusi i modelli distribuiti con il plugin. I modelli assenti non sono attivabili. Un template esterno può leggere in Twig le preferenze effettive tramite `appearance.resolve('photo', template_slug, album.id)`, usando uno slug stabile. Per integrare la scheda di una foto può usare `frontend/_series_photo.twig` nel ciclo della serie. Se disegna da sé numeri o didascalie, deve rispettare le chiavi `numbers`, `caption`, `touch` e `counter`. Il CMS non può riconoscere automaticamente un numero inserito come testo libero nella descrizione o incorporato nei pixel.
