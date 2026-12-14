# Export fixtures

Real exports from the sites and apps the imports read, one folder per origin, byte for byte as they were downloaded. `.gitattributes` keeps them out of git's line-ending conversion (`-text`), so CRLF files stay CRLF. A collection is `collection.csv`, a deck `deck-<name>.<ext>`.

These files are the specification: when an app changes its export, replace the file with the new one and fix the import, never the other way round. `ImportUploadTest::each_real_deck_export_is_recognised` uploads every deck here.

| File | Export | Shape |
| --- | --- | --- |
| `archidekt/deck-omnomnomnath.csv` | Archidekt deck, CSV | comma, LF; the commander in the `Commander` category |
| `archidekt/deck-equipment-voltron.csv` | the same, with secondary categories | adds `Secondary categories`; a partner legend (Akiri) is the first row, the commander (Cloud) further down |
| `deckbox/collection.csv` | Deckbox collection, CSV | comma, LF; no Scryfall id, lower-case set codes, `Printing Note` |
| `deckbox/deck-auntie-ool.csv` | Deckbox deck, CSV | `Count,Name,Section`, names only, the commander unmarked in `main` |
| `deckbox/deck-auntie-ool-scryfall-id.csv` | the same with "Scryfall ID" ticked | adds `Scryfall ID` |
| `deckbox/deck-auntie-ool.txt` | Deckbox deck, text | `1 Name`, the commander first, unmarked |
| `delver-lens/collection.csv` | Delver Lens collection | tab, LF; set names, no codes; `2x` counts |
| `delver-lens/deck-grixis.csv` | Delver Lens deck | tab, LF; `Is Commander?` empty on every row |
| `dragon-shield/collection.csv` | Dragon Shield collection | `"sep=,"` line, comma, CRLF; no Scryfall id |
| `dragon-shield/deck-omnath.csv` | Dragon Shield deck | `"sep=,"` line, CRLF; names only, sorted by card type, the commander unmarked |
| `manabox/collection.csv` | ManaBox collection | comma, CRLF, no final newline |
| `manabox/deck-angels.txt`, `manabox/deck-federation-fleet.txt` | ManaBox deck → export as text | `// COMMANDER`, the commander, a blank line, the main deck without a header |
| `moxfield/collection.csv` | Moxfield collection ("haves"), CSV | every field quoted, CRLF |
| `moxfield/deck-queen-marchesa.txt` | Moxfield deck → Download/Export → Copy Plain Text | `1 Name (SET) number`, `*E*`; the commander first, unmarked, the rest by name |
