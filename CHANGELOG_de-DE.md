# 6.3.0
* Neu: Optionale Einstellung im Admin-Bereich zum Hinzufügen von Nosto-Diagnose-Headern zu Kategorie- und Suchantworten.
* Neu: Bei Änderungen an einer Kategorie mit dynamischer Produktgruppe oder deren Regeln werden nur die betroffenen Produkte synchronisiert.
* Fix: Themes können nun die Storefront-Templates von Nosto überschreiben. Das Theme hat nun Vorrang vor Nosto. Themes, die einen Nosto-Block überschreiben, müssen daher parent() aufrufen (siehe README).
* Fix: Produktlistings werden nur einmal verarbeitet und Kategorie-Impressionen erst nach Ermittlung der finalen Ergebnisse gesendet.
* Fix: Vermeidung doppelter ausstehender Produktsynchronisierungen für Varianten desselben Hauptprodukts.
* Fix: Korrektur der Produktsynchronisierung beim Verschieben von Kategorien und bei Änderungen des Zuweisungstyps.
* Fix: Optimierung der Backend-Suche durch Reduzierung redundanter API-Aufrufe und Verbesserung der Antwortzeiten.

# 6.2.0
* Neu: Die Nosto-Suchantwort, die ausschließlich Facetten enthält, für 5 Minuten zwischenspeichern, um die Anzahl der API-Aufrufe auf gefilterten Kategorie- und Suchseiten zu reduzieren
* Fix: Synchronisierungsaufträge, deren Nachrichten in Nicht-Doctrine-Warteschlangen wie RabbitMQ verloren gegangen sind, werden nun als fehlgeschlagen markiert, sodass neue Synchronisierungen wieder starten können
* Fix: Bereichs- und Eigenschaftsfilter sind nach dem Laden der Seite in Shopware 6.7.14+ nicht mehr deaktiviert

# 6.1.39
* Fix: Behebt Abstürze der Storefront-Suche und korrigiert die Trefferzahl bei einseitigen Suchergebnissen, wenn Shopware Nosto-Treffer herausfiltert.

# 6.1.38
* Fix: Die Produktliste wird nun unmittelbar nach dem Anwenden eines Filters auf Kategorie- und Suchseiten mit Infinite Scrolling aktualisiert

# 6.1.37
* Fix: Betroffene Produkte synchronisieren, wenn sich dynamische Produktgruppenkategorien ändern
* Fix: Fehler auf Kategorie- und Suchseiten behoben, der bei Besuchern mit Tracking-Einwilligung auftrat, wenn für die Shop-Sprache kein Nosto-Konto verknüpft war
* Fix: Von Shopware angepasste Preise für Produkte und SKUs verwenden, wenn mehrere Währungen aktiviert sind
* Fix: Division-durch-null-Fehler verhindern, wenn das Limit der Storefront-Paginierung null ist oder fehlt
* Fix: Produktbild-URLs beim partiellen Laden beibehalten und Fehler durch falsche Collection-Rückgabetypen verhindern

# 6.1.36
* Fix: Die Produktvorschläge der Autovervollständigung sollten mit den Suchergebnissen für die Suche nach der Produktnummer übereinstimmen

# 6.1.35
* Fix: Kompatibilität mit Plugins von Drittanbietern, die die veralteten OD-Scheduler-Tabellen verwenden
* Fix: Es wird nun verhindert, dass Produktdetailseiten von Variantenprodukten aufgrund einer fehlerhaften Handhabung von Kollektionen bei der Produktkennzeichnung im Shop abstürzen

# 6.1.34
* Neu: Es wurde eine optionale Admin-Einstellung hinzugefügt, um den Lagerbestand und die Verfügbarkeit des übergeordneten Produkts anhand der aktiven Varianten zu berechnen.
* Fix: Verbesserte allgemeine Seitenperformance durch die Reduzierung unnötiger Datenbankabfragen und wiederholter Produktabfragen.
* Fix: Synchronisierungsaufträge, die ins Stocken geraten sind, weil ihre in der Warteschlange befindlichen Nachrichten verloren gegangen sind, werden nun erkannt und als fehlgeschlagen markiert, sodass neue Synchronisierungen erneut gestartet werden können
* Fix: Wenn das Plugin nun deaktiviert wird, werden seine noch nicht abgeschlossenen Synchronisierungsaufträge als fehlgeschlagen markiert

# 6.1.32
* Fix: Die Such-Sitzungsparameter werden nicht mehr in einem Cookie gespeichert

# 6.1.31
* Fix: Suche nach indizierter Produktkennung hinzufügen
* Fix: Das Problem, dass Produkt- und Kategorieänderungen während der Synchronisierung übersprungen wurden, wurde behoben, und die Geschwindigkeit der Katalogsynchronisierung sowie die Speicherauslastung wurden verbessert.
* Fix: „ProductHelper“ und „FullCatalogSyncHandler“ nehmen nun unterschiedliche Konstruktorargumente entgegen, sodass benutzerdefinierter Code, der diese Klassen erweitert, angepasst werden muss
* Fix: Der Ladevorgang der Suchseite wird nicht mehr überschrieben, sodass andere Sucherweiterungen weiterhin funktionieren, wenn die Nosto-Suche für eine Anfrage nicht aktiv ist.
* Fix: Verhindern, dass Seiten, die über die erste Seite hinausgehen, bei der Suche zurück zur ersten Seite weitergeleitet werden
* Neu: Optionale Einstellung, um nur die zu einem Vertriebskanal gehörenden Kategorien zu senden – dies ändert die Kategoriepfade in Nosto führen Sie daher nach der Aktivierung eine vollständige Produktsynchronisierung durch

# 6.1.30
* Fix: „Vary“ zur Anfrage hinzugefügt, um ein Caching-Problem zu beheben

# 6.1.29
* Neu: Unterstützung von Stichwort-Facetten
* Neu: Plugin-Version an Nosto senden

# 6.1.28
* Fix: Sicherstellen, dass beim Löschen von Varianten in der Warteschlange bei der Produktsynchronisierung vollständige Produktnummernzuordnungen verwendet werden
* Fix: Bei der Auflösung der Synchronisierungskonfiguration für die erste verfügbare Variante den Vertriebskanal und den Sprachkontext berücksichtigen

# 6.1.27
* Fix: Cookie-Consent-Migrationen zur Unterstützung von MariaDB aktualisiert
* Fix: Fehler beim Plugin-Update behoben, der durch einen Servicefehler beim Anwenden des Standardwerts für die Produktkennung verursacht wurde

# 6.1.26
* Fix: Die Artikelnummer als Standard festlegen statt ID
* Fix: Die Art und Weise, wie sich der Scheduler am Message-Bus anmeldet, wurde optimiert, um einen Speicherengpass bei der Aktivierung von Plugins zu vermeiden.
* Fix: Die Einstellung „enableCache“ kann pro Vertriebskanal und Sprache konfiguriert werden
* Neu: Berücksichtigung der Cookie-Einwilligung – Modus „Kundendaten senden“ (basierend auf Cookie / immer / nie), doNotTrack bei fehlender Einwilligung, und die Backend-Synchronisierung berücksichtigt dies

# 6.1.25
* Fix: Routing bei der Bestellsynchronisierung bei mehreren Vertriebskanälen, die dieselbe Sprache verwenden
* Fix: Fallback bei Suche/Angebotsanzeige
* Fix: "CachedCategoryRoute" optional, wenn der Dienst nicht verfügbar ist

# 6.1.24
* Fix: Optimierung des Scheduler-Ladevorgangs, um Speicherprobleme bei der Aktivierung von Plugins und beim Neuaufbau des Caches zu vermeiden

# 6.1.23
* Fix: Kategorien werden nur exportiert wenn url und urlPath existieren

# 6.1.22
* Fix: Administrations-Icon aktualisiert

# 6.1.21
* Neu: Anzahl der Filterwerte und Medien für Filter hinzugefügt

# 6.1.20
* Neu: Verbesserte Suchanalysen durch Übermittlung des Grundes für die Suchart mit den Anfragen
* Fix: Verbesserung der Anzahl der Bewertungen

# 6.1.19
* Fix: (Experimentell) Aktualisierung der Nosto-Dokumentation zum MCP-Tool

# 6.1.18
* Fix: Die richtige Währung für den Produkt-Sync verwenden, wenn Multi-Währung deaktiviert ist
* Fix: Die Sichtbarkeit im Sales Channel berücksichtigen, damit nur zugewiesene Produkte an Nosto synchronisiert werden
* Fix: Fehler vermeiden, wenn Shopware-Context- oder Criteria-Objekte nicht serialisierbare Werte enthalten

# 6.1.17
* Neu: (Experimentell) Bereitstellung des Nosto Documentation MCP-Tools

# 6.1.16
* Fix: Ein Problem bei der Synchronisierung inaktiver Produkte wurde behoben
* Fix: Ein Problem beim Deaktivieren von Filterwerten wurde behoben

# 6.1.15
* Fix: Migrationsfehler werden verhindert, wenn erwartete Tabellen oder Spalten fehlen
* Fix: Die Migrationsverarbeitung im Job Scheduler wurde verbessert, um Abstürze aufgrund von Schema-Inkonsistenzen zu vermeiden

# 6.1.14
* Fix: Schutz für den Zugriff auf die Konfigurationstabelle während der Deinstallation hinzugefügt

# 6.1.13
* Fix: Migrationskorrekturen

# 6.1.12
* Fix: Verbesserungen von Monitoring und Debugging

# 6.1.11
* Fix: Anpassungen der Nosto-Einstellungsvererbung

# 6.1.10
* Fix: Fix für Vererbungen

# 6.1.9
* Fix: Autowiring Unterstütztung für den Such-Controller hinzugefügt
* Neu: Verbesserung der Suchanalysen durch Übermittlung des Suchtyps mit den Anfragen

# 6.1.8
* Fix: Fehlende Funktion „pageFull()" im CMS-Dekorator aktualisiert

# 6.1.7
* Fix: Produktsynchronisierungsleistung
* New: Unterstützung für mehrere Währungen hinzugefügt
* Fix: Positionierung der Paginierung bei Produktlisten
* Fix: Preisberechnungen, wenn keine Steuern vorhanden sind

# 6.1.6
* Fix: Optimierung der Stellenanzeigenseite
* Fix: Abhängigkeitsmigrationen bei der Installation/Aktualisierung von Plugins ausführen

# 6.1.5
* Fix: Post-Filter beibehalten

# 6.1.4
* Fix: Zurücksetzten der Verarbeitung von externen Filter in Produktlisten und Suchrouten

# 6.1.3
* Fix: Aktualisierung des GitHub-Actions-Release-Workflows. Keine Laufzeit- oder Verhaltensänderungen.

# 6.1.2
* Fix: Fallback auf erste verfügbare Variante, wenn Hauptprodukt nicht festgelegt ist
* Fix: Externe Filter in Produktlisten und Suchrouten verarbeiten
* Fix: Produktsynchronisierungsleistung und Fehlerbehandlung verbessern
* Fix: Kompilierte Assets aktualisieren

# 6.1.1
* Fix: Duplikatsprüfung vor dem Einfügen von Produkten in das Änderungsprotokoll hinzufügen
* Fix: Fehlendes ProductListingResultEvent in ProductSearchRoute senden
* Fix: Zusätzliche Logging für die Produktsynchronisierung

# 6.1.0
* Fix: Filter-Cookies klein halten, indem ihre Daten im Cache gespeichert werden
* New: Produktsynchronisierung pro Verkaufskanal aufteilen, damit mehrere Consumer parallel schneller laufen, mit zusätzlichem Caching für wiederverwendete Daten
* New: Nosto-Kriterien-Titel für Produktsynchronisierungsabfragen hinzufügen, um das Debugging zu verbessern
* Fix: Doppelte Laden der Kindproduktdaten während der Produktsynchronisierung verhindern
* Fix: Zusätzliches Logging für den Produktsynchronisierungsablauf unter dem Feature-Flag hinzugefügt
* Fix: Job Scheduler Update - Verbesserte Fehlerbehandlung im JobExecutionHandler und Einführung von Prüfungen auf das Vorhandensein von Jobs

# 6.0.15
* Fix: Unterstützung für SearchPageLoader-Injektion in Shopware version 6.7.2.0

# 6.0.14
* Neu: Möglichkeit, eine Standard-Bild-URL festzulegen, die verwendet wird, wenn für das Produkt kein Bild festgelegt ist.
* Fix: Keine Ergebnisanalyse für die Suche senden, wenn die Weiterleitung aktiviert ist.
* Fix: Fehlende benutzerdefinierte Felder zum Produkt-Tagging hinzufügen.
* Fix: Überwachung der Cookie Erstellung, um Nosto zu initialisieren.

# 6.0.13
* Fix: "searchToken"-Fehler aktualisiert
* Neu: Neue Felder zum Nosto-Produkt hinzugefügt, um den Preis pro Einheit an Nosto zu senden
* Fix: Verhindert undefinierte Fehler bei A/B-Tests
* Fix: Paginierung
* Fix: "Ghost"-Variante für sw-button-process

# 6.0.12
* Fix: Verbesserungen bei der Bestellverfolgung für Search und CM2 Analytics

# 6.0.11
* Fix: Refactor initTags, um geladene Tags anstelle von Tag-Feldschlüsseln für die Wertabfrage wiederzuverwenden.

# 6.0.10
* Neu: Überprüfung der Lagerbestände für das günstigste Produkt

# 6.0.9
* Fix: Synchronisierungsgröße ist nun konfigurierbar
* Fix: Tags anhand von IDs direkt aus der Datenbank abrufen

# 6.0.8
* Fix: Cache in Navigationsseiten werden nur verarbeitet, wenn Kategorie-Merchandising aktiviert ist

# 6.0.7
* Fix: Fehlende/inkonsistente Such- und Kategoriefilter
* Fix: Übermäßiges Logging
* Fix: Produkt-Tagging für Produkte ohne Varianten

# 6.0.6
* Fix: nostoCookieFilter verursacht Serverfehler und überschreitet die Cookie-Längenbeschränkung
* Fix: Aktualisierung der nosto-Filter auf CM2

# 6.0.5
* Fix: Fehlende Übersetzung für das customFields-Array hinzugefügt
* Fix: Übergabe von Associations an options.group
* Fix: Synchronisationsprobleme für FTP behoben
* Fix: searchAnalytics aktualisiert, um die neue GraphQL-Mutation zu verwenden und AB-Testing-Tracking hinzuzufügen
* Fix: Möglichkeit hinzugefügt, einen Job über die UI abzubrechen

# 6.0.3
* Fix: „translate=„no"" für Tagging hinzufügen
* Fix: nostoCookieFilter verursacht Serverfehler und überschreitet die Cookie-Längenbeschränkung
* Fix: Auslösen des Such-Fallback-Mechanismus verhindern, wenn Nosto keine Produkte zurückgibt
* Fix: Konflikt mit TrustedShops-Plugin aufgrund fehlender Null-Prüfung
* Fix: UTM-Tag wird nur beim Aktualisieren der Seite (Suche) angewendet
* Fix: Nosto-Job Listing – verbesserte Ladezeiten
* Neu: Verbesserungen der Überwachungs-/Debug-Seite

# 6.0.2
* Fix: Null-Wert beim Aufbau des Kategoriebaums
* Fix: Nosto-Scheduler-Job fehlgeschlagen oder bereits aktiv
* Fix: Composer-Installation erfordert manuellen Backend-Build
* Fix: Hängender Produktabgleich
* Neu: Suche/CM-Vorschau mit nostodebug
* Neu: Export von Suchbegriffen aus SW zu Nosto

# 6.0.1
* Neu: Senden von zusätzlichen Daten für Produkte und Varianten an Nosto
* Neu: Migration von Vuex zu Pinia
* Fix: Verbesserte Produktkennzeichnung für Crawler und Nosto Personalisierung
* Fix: Verbesserte Informationen und Status für Sync-Jobs
* Fix: Domain-URL-Validierung hinzugefügt und Label und Hilfetext aktualisiert
* Fix: Redundante Suchaufrufe durch einmaliges Abrufen von Filtern reduziert

# 6.0.0
* Neu: Kompatibilität mit Shopware 6.7
* Neu: Möglichkeit, Caching für Such- und Kategorieseiten zu deaktivieren und anzupassen, wodurch Analytics und die Nosto-Personalisierung verbessert werden.
* Neu: Das Öffnen der Produktdetailseite ist nun möglich, wenn die Suche genau ein Ergebnis liefert.
* Neu: Möglichkeit die Shopware Sichtbarkeit zu verwenden um nach Such-/Category Merchandising Produkten zu filtern (Eine voller Poduktkatalog-Synchronisation is dafür notwendig).
* Fix: Behoben, dass Nosto-Responses fehlerhafte Kombinationen aus Daten und Fehlern enthielten und somit scheiterten.
* Fix: Category Merchandising nutzt nun korrekte SEO-Kategorienamen.
* Fix: Verwendung des Standard-Kategorienamens, falls keine Übersetzung vorliegt.
* Fix: Suchprobleme bei der default Verwendung von Elasticsearch wurden korrigiert.
* Fix: Search Analytics wurden versendet wenn es kein Suchergebnis gab.
* Fix: Entfernen des Feature-Flags zum Versand von Search-Analytics (Analytics werden jetzt immer versendet).

# 5.1.4
* Neu: Synchronisation für Kategorie URL's und Verbesserung des Kategorie Taggings.

# 5.1.3
* Fix: Ein Problem wurde behoben, bei dem zwei redundante Optionen – "Empfehlung" und "Top-Ergebnisse" – bei der Sortierung für Suche/Kategorie angezeigt wurden.
* Fix: Ein Problem mit Suchfehlern wurde behoben, das auftrat, wenn keine Cookie-Einwilligung erteilt wurde.
* Fix: Das Error Handling bei der Produktsynchronisation wurde verbessert.

# 5.1.2
* Fix: Es wurde ein Fehler behoben, bei dem der Routenname für das Nosto Analytics Tracking inkorrekt war und Requests fehlgeschlagen sind.

# 5.1.1
* Fix: Behebt ein Problem, bei dem Nosto auf der Produkt Listing Page geladen wurde, obwohl die Konfiguration deaktiviert war.
* Neu: Wir haben einen Cookie Check für die Search Analytics hinzugefügt.
* Neu: Eine neue API im Plugin ist verfügbar, um Multi Currency von Shopware zu unterstützen.
* Fix: Behebt ein Problem mit unserem Fallback Mechanismus für Plugin Versionen >= 5.0.0.

# 5.1.0
* Neu: Die Synchronisierung für neue custom fields in Nosto wird jetzt unterstützt (release-date, mfg-part-number, gtin-ean).
* Bug: Search Analytics – Ein Fehler wurde behoben, bei dem das click event auf product links nicht ausgelöst wurde.
* Bug: Ein Fehler wurde behoben, der zu redundanten Sortierungsoptionen führte.
* Neu: Unterstützung für Shopware’s default search sorting wurde eingeführt.
* Fix: Ein Problem wurde behoben, das filter styles auf Kategorieseiten durch das Plugin beeinflusst hat.
* Fix: Fehlerhafte error messages in den logs wurden korrigiert, um die Lesbarkeit und Fehlersuche zu verbessern.
* Fix: Fehlerhaftes Produkt Mapping in Shopware orders wurde behoben, sodass Haupt Produkt ID’s nun korrekt zugewiesen und Varianten Beziehungen erhalten bleiben.
* Change: Tagging und order Tracking Logik wurden optimiert, um das Verhalten bei der Produkt Erstellung anzugleichen, inklusive Anpassungen für die Storefront Präsentation.
* Change: Die Verarbeitung von ausgewählte Varianten in der Storefront Präsentation wurde aktualisiert, sodass Verfügbarkeitsstatus, Aktivität und Ausverkaufseinstellungen korrekt mit dem Nosto Produkt Katalog synchronisiert werden.
* Change: Die Nosto Synchronisations-Logik wurde angepasst, um das Verhalten des Shopware Storefronts für die Option "Einzelnes Produkt anzeigen (Hauptprodukt)" korrekt abzubilden.
* Change: Die Nosto Synchronisations-Logik wurde angepasst, um das Verhalten des Shopware Storefronts für die Option "Expand property values in product listings (No property selected)" zu unterstützen.

# 5.0.2
* Fix: Ein Bug im Product-Click Tracking wurde behoben, um die richtige Route und erforderlichen Attribute für die Search-Analytics zu verwenden.

# 5.0.1
* Fix: Wir haben einen Timeout für das Category Merchandising hinzugefügt und einen User-Agent für die Search Analytics hinzugefügt.

# 5.0.0
* Feature: Such- und Kategorie Analytics sind jetzt verfügbar
* Neu: Es ist jetzt möglich, mehrere Property Werte zu senden, anstatt nur den letzten Wert.
* Neu: Dem Search-Request wird nun ein X-Nosto-Integration-Header mit der Plugin-Version hinzugefügt.
* Neu: Wir haben einen Fallback-Mechanismus für Such- und Kategorieseiten implementiert, falls der Service nicht verfügbar ist.
* Fix: Bestellungen werden nun korrekt an Nosto gesendet und in den Performance-Metriken abgebildet.
* Fix: Inaktive Produkte wurden nicht an Nosto übertragen.
* Fix: Der Fehler „Call to a member function getId() on null“ während der Produktsynchronisierung wurde beseitigt.
* Fix: Ein Fatal Error beim Hinzufügen und Entfernen einer Preisregel aufgrund ausgelaufener Produkte wurde korrigiert.
* Fix: Ein Problem, bei dem StockFieldOptions::tryForm() mit dem Wert „null“ in der Produktsynchronisierung aufgerufen wurde, ist behoben.
* Fix: Ein Unterschied zwischen den Ergebnissen in der Suchergebnisseite und der Auto-Complete Funktionalität wurde beseitigt.

# 4.2.9
* Fix: Ein Fehler im Zusammenhang mit einer inkorrekten productID im cart tagging und cart events wurde behoben.
* Neu:  Synchronisiere die erste verfügbare Variante als Produkt, wenn das Produkt im Ausverkauf ist und nicht auf Lager ist
* Fix: Ein Nullreferenzfehler im Nosto-Integrations-Plugin wurde behoben, indem eine ordnungsgemäße Handhabung von null-Werten bei SalesChannelProductEntity-Objekten sichergestellt wurde.

# 4.2.8
* Fix: Fehler bei der Produktkennzeichnung behoben
* Fix: Geplante Changelog-Updates wurden nicht ausgelöst

# 4.2.7
* Fix: Ein Problem behoben, bei dem ein Cookie-Fehler in der Konsole angezeigt wurde.
* Fix: Filter-Styling für Suche und Kategorie-PLPs wurden angeglichen.
* Fix: Ein Problem behoben, bei dem Verkäufe im Nosto-Backend nicht korrekt getracked wurden.
* Change: Kategorien ohne Produkte zeigen eine genauere Nachricht für den User.
* Fix: Ein Problem behoben, bei dem die Anzahl der Suchergebnisse nicht korrekt angezeigt wurde.

# 4.2.6
* Feature: Funktion hinzugefügt um Cookie-Zustimmungsabhängigkeit auszuschalten
* Fix: Fehler behoben der dafür sorgte, dass nach Änderung der öOrtierung die Seitennummerierung ausgeblendet wurde
* Fix: Erhöhte Timeout-Zeit beim Senden von Produktdaten an Nosto, um weniger Fehlalarme bei Synchronisierungsproblemen zu verursachen

# 4.2.5
* Fix: Inklusion von Produktnummern im Order-Tagging, für Fälle in denen die Produktnummer anstelle der Product-ID als Identifikation genutzt werden.
* Fix: Warnung hinzugefügt die ausgespielt wird, wenn die Nosto-Identifikation geändert wird.
* Fix: Refaktorierung des Produkt-Generators bei der Erstellung von Produktvariationen.

# 4.2.4
* Fix: Verfügbare Produkte werden in SKU's nicht angezeig
* Feature: In den selten Fällen in denen die Nosto API nicht reagiert wird Nosto nun auf die Standart Shopware Suche zurückfallen.

# 4.2.3
* Feature: Eine Konfigurationsoption hinzugefügt, um festzulegen, ob Daten für abgebrochene Warenkörbe in der entsprechenden Tabelle gespeichert werden sollen.
* Fix: Die Paginierung verschwand, wenn die Sortierreihenfolge geändert wurde.
* Änderung: Verbesserte deutsche Übersetzungen für den Nosto-Job-Scheduler.

# 4.2.2
* Fix: Ein Problem wurde behoben, bei dem die Category Merchandising 2 Sortierung aufgrund von Änderungen in der Verarbeitung der Suchabfrage nicht korrekt angewendet wurde.

# 4.2.1
* Fix: Daten für abgebrochene Warenkörbe werden jetzt effizienter und leistungsstärker gespeichert.
* Fix: Category Merchandising beinhaltet nun korrekte Paginierung bei Änderung der Sortierreihenfolge.

# 4.2.0
* New: Neuer geplanter Bereinigungsjob zum Entfernen alter Nosto-Warenkorbdaten hinzugefügt
* Fix: Such- und Kategorie-Merchandising-Konflikt mit anderen Plugins auf einer Suchseite
* Fix: Kategorien werden beim Tagging nicht erkannt

# 4.1.0
* New: Übergeordnete Kategorien werden nun für Category Merchandising 2 exportiert

# 4.0.0
* Beachten Sie, dass diese Version nur Shop-Versionen ab v6.6.0 unterstützt
* Fix: Verwendung entfernter Klassen und Dateien ersetzt.
* Neu: Controller-Routen verwenden die neue Attributdeklaration.
* Änderung: Erweiterungskonfigurationsseite verwendet nun Vue3

# 3.2.0
* New: Übergeordnete Kategorien werden nun für Category Merchandising 2 exportiert

# 3.1.2
* Fix: Suche und Category Merchandising 2 Produktsortierung nach einer Produktnummer

# 3.1.1
* Fix: Fehlerhafte suche bei konfigurierter Produktnummer als Nosto ID in ther Pluginkonfiguration
* Fix: Fehler im Produktsynchronisierung bei Produkten im Ausverkauf
* Fix: Fehler bei Produkten mit der Storefront-Präsentation "Hauptprodukt" für Produkte mit Varianten

# 3.1.0
* Neu: Support für mehr Optionen in der Storefront-Darstellung

# 3.0.0
* Beachten Sie, dass diese Version nur Shop-Versionen ab v6.5.4 unterstützt 
* Funktion: Unterstützung der nativen Nosto Search und Category Merchandising 2 
* Funktion: Möglichkeit, sprachspezifische Plugin-Konfigurationen hinzuzufügen 
* Funktion: Konfiguration zum Ausschließen von Produkten innerhalb spezifischer Kategorien 
* Funktion: Die Produktsynchronisierung berücksichtigt nun die Storefront-Präsentation jedes Produkts 
* Änderung: Wechsel zu einer OpenSource-Lizenz

# 2.5.1
* Fix: Einige Formulierungen/Tippfehler behoben
* Fix: Es wurde ein Problem behoben, das bei einigen Kunden auftreten konnte, nachdem sie die Shop-Sprache geändert hatten.
* Fix: Die vollständige Katalogsynchronisierung und die geplante Synchronisierung erfordern jetzt möglicherweise mehr als einen Worker.
* Fix: Es wurde ein Problem behoben, bei dem das Markenbild vom Nosto-Crawler entfernt werden konnte (aber über API/Sync hinzugefügt wurde).
* Fix: Es wurde ein Problem behoben, bei dem Produktbilder nicht mit der Reihenfolge übereinstimmten, in der sie sich in Shopware befinden.

# 2.5.0
* Neu: Konfigurationsoption auf der Plugin-Konfigurationsseite hinzugefügt, mit der nun in Tagen angegeben werden kann, wie lange alte verarbeitete geplante Jobs (im Nosto-Plugin geschulte Jobs) gespeichert werden sollen.
* Fix: Ein Problem mit Varianten der Produktausgabe in Produktempfehlungen vs. Merchandising wurde behoben
* Fix: Verbesserte Leistung des Synchronisierungsvorgangs für den vollständigen Katalog (Schaltfläche „Synchronisierung des vollständigen Katalogs“ auf der Nosto Grid-Seite im Adminpanel). Dies sollte das Problem für Kunden lösen, die große Mengen an Produkten auf ihrer Website haben und das Problem haben, dass „nicht alle Produkte im Nosto-Admin-Bereich angezeigt werden“.

# 2.4.3
* Fix: Es wurde ein Problem behoben, bei dem neu hinzugefügte Produkte (zu dynamischen Gruppen oder manuell) nicht im Store angezeigt wurden.
* Fix: Produktherstellerdaten, die an Nosto gesendet werden, enthalten jetzt eine Variable „brand-image-url", die in Nosto-Vorlagen verwendet werden kann, wenn das Bild verfügbar ist.

# 2.4.2
* Fix: Div-Klasse Nosto-Integration-Block entfernt, um die Nostoelemente zu wickeln

# 2.4.1
* Fix: Das Problem wurde behoben, bei dem Analyse-Gesamtdaten im Nosto-Dashboard fehlerhaft verfolgt wurden
* Fix: Es wurde ein Problem behoben, das dazu führte, dass der Nosto-Crawler Produkte sporadisch einstellte

# 2.4.0
* Feature: Feature-Unterstützung für „Produkte nach Ausverkauf ausblenden“ hinzugefügt
* Fix: Problem behoben, bei dem Produkte vor Ort auf Lager waren, in Nosto jedoch OOS

# 2.3.1

* Fix: Logik zur „Vollständigen Katalogsynchronisierung“ hinzugefügt, die Probleme mit Produktvarianten löst (Produkte werden basierend auf der Darstellung der Produktvariantenkonfiguration im Laden rabattiert)
* Fix: Ein Problem, bei dem einige Produkte in Nosto Merchandising und Katalog eingestellt wurden.
* Fix: Die Produkte werden nicht vertauscht, nachdem die Positionen der Produkte geändert wurden
* Fix: Das Problem, wenn Produkt-Tags/benutzerdefinierte Felder nicht synchronisiert werden können

# 2.3.0

* Fix: Das Problem beim Zuweisen einer dynamischen Gruppe von Merchandising-Produkten zu Kategorien wurde behoben.
* Neu: Funktionalität für Buchhaltungskategorien mit dynamischen Produktgruppen hinzugefügt.
* Neu: Es wurde eine neue GraphQL-API zum Sammeln der Kategorienliste hinzugefügt, um unser Category Merchandising-Produkt besser zu unterstützen.

# 2.2.1

* Behebung: Das Problem wurde behoben, das bei einigen Kunden auftreten konnte, wenn die Nosto-Empfehlungs-/Merchandising-Seite abstürzte, wenn die Produktkennung auf „Produktnummer“ eingestellt war.

# 2.2.0

* Besonderheit: Die Nosto-Cookies sind First-Party-Cookies. Das Plugin setzt die Cookies als unbedingt erforderlich und lädt sie immer, anstatt sie als etwas zu bewerten und sie optional nach der Auswahl des Benutzers zu laden

# 2.1.0

* Hinzugefügt: ID jeder Produktkategorie zu einem Produktdatenobjekt hinzugefügt, bevor es an den Nosto-Service gesendet wird.
* Fix: Das Problem wurde behoben, wenn der Schalter „Variationen aktivieren" keinen Einfluss auf die Produktdatenstruktur hatte, die an den Nosto-Dienst gesendet wurde.

# 2.0.2

* Fix: Das Problem wurde behoben, wenn der Empfehlungsfilter für einige Benutzer nicht wie vorgesehen funktionierte.
* Fix: Das Problem wurde behoben, bei dem Nosto-Widgets auf der Seite, auf der sie hinzugefügt wurden, Fehler verursachen konnten.

# 2.0.1

* Fix: Das Problem mit Konfigurationsbenennungen wurde behoben.

# 2.0.0

* Kompatibilitätsfreigabe mit Shopwrae 6.5^
* Fix: Verwendung entfernter Klassen und Dateien ersetzt.
* Fix: Das Problem wurde behoben, das bei einigen Plugin-Benutzern während der Datensynchronisierung über das Shopware-Admin-Panel auftrat.
* Fix: Kleinere Änderungen an Erweiterungskonfigurationsklassen/-vorlagen (auf der Erweiterungskonfigurationsseite).
* Neu: Job Scheduler Update – Kompatibilität mit Shopawre 6.5^-Versionen implementiert.
* Neu: Job-Scheduler-Update – Job-Scheduler-Handler erweitern jetzt empfohlene Schnittstellen.
* Neu: Controller-Routen verfügen jetzt über eine Annotationsdeklaration im neuen Format.
* Neu: Einige vorgenommene Änderungen machen die Erweiterung abwärtsinkompatibel. Sie können die Abhängigkeiten in der Datei „composer.json“ sehen.

# 1.0.18

* Der Fehler wurde behoben, indem Kriterien zur Nosto-Sortiermethode hinzugefügt wurden

# 1.0.17

* Kleinere Fehlerbehebungen: Es wurde ein Problem behoben, bei dem Website-Besucher auf der Storefront auf einen Fehler stoßen konnten, nachdem sie den Checkout erreicht und zur vorherigen Seite zurückgekehrt waren.

# 1.0.16

* Unterstützung für die Funktionalität „Warenkorb wiederherstellen“/„Warenkorb verlassen“ hinzugefügt. Jetzt erhält der Nosto-Dienst neben allen anderen Kartendaten auch den Link „restore_cart“. 

# 1.0.15

* Fix: Problem behoben, das bei einigen Benutzern bei der „vollständigen Produktsynchronisierung“ auftreten kann. Fehlermeldung: Countable|array int bereitgestellt
* Fix: Doppelter Text für die Tooltip-Beschreibung der Nosto-Konfigurationsoption (Adminpanel)

# 1.0.14

* Neu: Hinzufügen der Auswahl des Nosto-Produktidentifikators
* Neu: Hinzufügen aller Informationen im Zusammenhang mit Cross-Selling

# 1.0.13

* Fix: Ladevorgang von ProductCloseoutFilter für ältere Versionen korrigiert
* Fix: Produkt-Hauptvarianten-Konfigurationslader für ältere Version entfernt

# 1.0.12

* Neu: Hauptproduktinformation hinzugefügt

# 1.0.11

* Fix: Problem der Tag-Ladebeschränkung behoben

# 1.0.10

* Neu: Tag-Auswahl von Tag-Werten anstelle von benutzerdefinierten Feldern hinzugefügt

# 1.0.9

* Neu: Hinzufügen von Produktbeschriftungen zu den benutzerdefinierten Feldern von Nosto Product
* Neu: Produktnummer zu den benutzerdefinierten Feldern von Nosto Product hinzugefügt

# 1.0.8

* Neu: Nosto js Objekt auf CMS Seiten mit addSkuToCart, addProductToCart, addMultipleProductsToCart Methoden hinzugefügt

# 1.0.7

* Neu: Cross-Selling-Synchronisation hinzugefügt
* Fix: Berechnung des festen Bruttopreises für Nosto-Produkte

# 1.0.6

* Neu: Inventarauswahl in der Nosto-Konfiguration hinzugefügt
* Fix: Nosto js Problem auf der Kassenseite behoben

# 1.0.5

* Neu: Recommended Sortieroption für Merchandising hinzugefügt
* Fix: Speicherung und Validierung der Nosto-Konfiguration behoben

# 1.0.4

* Neu: Kompatibilität mit benutzerdefinierten Produktseiten hinzugefügt
* Neu: Kompatibilität mit nicht-skalaren benutzerdefinierten Feldern hinzugefügt
* Neu: Domainauswahl für Multidomainshops hinzugefügt
* Fix: Problem mit dem Kategorie Merchandiser Konto behoben

# 1.0.3

* Fix: Merchandiser der festen Kategorie

# 1.0.2

* Neu: Kompatibilität mit benutzerdefinierten Designs hinzugefügt
* Neu: Erforderliche Felder werden als nicht erforderlich markiert, wenn das Konto nicht aktiviert ist
* Fix: Kontext wird für Hintergrundprozesse beibehalten
* Fix: Alle Daten während der Deinstallation entfernt
* Fix: Serverseitig generierte Cookies im Zusammenhang mit den Berechtigungen behoben
* Fix: Serverseitig generierte Cookies im Zusammenhang mit den Berechtigungen behoben
* Fix: Fälle von leeren Kategorien, Produktbildern und Produkt-URLs behandelt
* Fix: CSS entfernte "wichtige" Schlüsselwörter
* Fix: UI für Nosto CMS-Element korrigiert

# 1.0.1

* Neu: API-Schlüsselvalidierung in Nosto-Konfiguration hinzugefügt
* Neu: Cookie-Berechtigungen für Nosto-Tracking hinzugefügt
* Neu: Kompatibilität mit den neuesten Versionen von Shopware hinzugefügt
* Neu: Übersetzungen für das gesamte Modul hinzugefügt
* Fix: Schlüssel für benutzerdefinierte Felder in Nosto-Konfiguration in Beschriftung geändert

# 1.0.0

* Implementierung der grundlegenden Plugin-Funktionalität
