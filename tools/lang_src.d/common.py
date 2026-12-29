# -*- coding: utf-8 -*-
"""Words that every department shares, and

THE POLISH TERMS -- one word for one thing, in every file. tests/lang_plural_test.php holds the Polish texts to them:

  * the reader is addressed with a capital -- Ty, Twój (Twoja, Twoje, Twojego…), Ciebie, Cię, Ci, Tobie,
    Tobą -- in the middle of a sentence too, as in a letter; "ci, którzy" ("those")
    is not the reader and stays small
  * administrator -- never "admin" for a person ("Hasło administratora", "dla administratorów"); "Admin"
    stays only as the NAME of the panel's group and of the default account
  * blacklista / whitelista -- the tracker's two modes and their files -- never "czarna lista"; a torrent is
    added to the whitelist ("Dodaj do whitelisty"), never "awansowany"
  * blokada, zablokowany -- of a hash, an address and an account alike -- never "ban", "zbanowany", "zawieszony"
  * firewall -- never "zapora"; janitor -- never "sprzątacz"; mostek logowania -- never "most"
  * limit ruchu przychodzącego, budżet ruchu wychodzącego, sonda stabilności -- never "limit wejściowy",
    "limit przychodzący", "test stabilności"; wątki UDP (OpenTracker's), jednostka (systemd's), rój (never "swarm")
  * seedy, leecherzy (seedów, leecherów); torrenta, not "torrentu"; link, not "odnośnik"
  * emoji are characters, emotki the site's pictures, naklejki the big ones -- never "emote"; selektor (emoji,
    emotek) -- never "wybierak"
  * Shoutbox, in the middle of a sentence shoutboks-: "w shoutboksie"; what is written there is a wpis
  * kody zapasowe (of the second factor), katalog członków, CAPTCHA with its endings (CAPTCHĘ, CAPTCHY)
  * a report's states: Oczekuje na rozpatrzenie, W trakcie, Rozpatrzone, Zablokowane, Zarchiwizowane / zamknięte
  * nothing says whether the reader is a he or a she: no "napisałeś", no "zalogowany(-a)"
  * Polish quotation marks: „tak” -- the straight ones only in something to copy
  * usuwać / usunąć -- "kasować" is not a second verb for the same thing in one sentence
  * the ellipsis is one character: … -- never three full stops
  * a count stands where its form is right for every number: a counted word has its three forms
    (X_one, X_few, X_many — includes/lang.php langPluralKey()), or the number is a label's value
    ("torrentów: 5", "(5)")
  * a button, a heading or a page named inside a sentence is {=its.key}, not its words written again (tools/lang_src.py)
"""

add('common', {
    'language': ('Language', 'Język'),
    'loading': ('Loading…', 'Wczytywanie…'),
    'close': ('Close', 'Zamknij'),
    'cancel': ('Cancel', 'Anuluj'),
    'delete': ('Delete', 'Usuń'),
    'dow_1': ('Mon', 'pon'),
    'dow_2': ('Tue', 'wt'),
    'dow_3': ('Wed', 'śr'),
    'dow_4': ('Thu', 'czw'),
    'dow_5': ('Fri', 'pt'),
    'dow_6': ('Sat', 'sob'),
    'dow_7': ('Sun', 'niedz'),
    'save': ('Save', 'Zapisz'),
    'skip_to_content': ('Skip to the content', 'Przejdź do treści'),
    'sign_in': ('Sign in', 'Zaloguj się'),
    'sign_out': ('Sign out', 'Wyloguj się'),
    'none': ('none', 'brak'),
    'go_account': ('Go to your account', 'Przejdź do swojego konta'),
    'back_home': ('Back to the front page', 'Wróć na stronę główną'),
    'register': ('Register', 'Zarejestruj się'),
    'create_account': ('Create an account', 'Załóż konto'),
    'check': ('Check', 'Sprawdź'),
    'result': ('Result', 'Wynik'),
})

add('js.common', {
    'loading': ('Loading…', 'Wczytywanie…'),
    'saving': ('Saving…', 'Zapisywanie…'),
    'delete': ('Delete', 'Usuń'),
    'edit': ('Edit', 'Edytuj'),
    'cancel': ('Cancel', 'Anuluj'),
    'confirm': ('Confirm', 'Potwierdź'),
    'ps_since': ('since :date', 'od :date'),
    'try_again': ('Try again', 'Spróbuj ponownie'),
    'working': ('Working…', 'Trwa…'),
    'close': ('Close', 'Zamknij'),
    'failed': ('Failed.', 'Nie udało się.'),
    'helper_silent': ('The helper did not answer.', 'Pomocnik nie odpowiedział.'),
    'done': ('Done.', 'Gotowe.'),
    'net_offline': ('No connection. Check the network and try again.', 'Brak połączenia. Sprawdź sieć i spróbuj ponownie.'),
    'invalid_response': ('Invalid server response (HTTP :status)', 'Nieprawidłowa odpowiedź serwera (HTTP :status)'),
    'session_expired': ('Your panel session has expired — sign in again to carry on.',
        'Sesja panelu wygasła — zaloguj się ponownie, aby kontynuować.'),
    'sign_in_again': ('Sign in again', 'Zaloguj się ponownie'),
    'lang_kept': ('The language could not be changed. What you typed is still here.', 'Nie udało się zmienić języka. To, co wpisano, dalej tu jest.'),
    'session_ending_fixed': ('The longest time for one sign-in is almost over: the panel closes in a minute. Save what you are doing.',
        'Mija najdłuższy czas jednego logowania: panel zamknie się za minutę. Zapisz to, co robisz.'),
    'session_ending': ('Nothing has been done here for a while: the panel closes in a minute.',
        'Od dłuższej chwili nic tu nie robisz: panel zamknie się za minutę.'),
    'session_stay': ('Stay signed in', 'Zostań'),
    'logout_failed': ('The panel is still open.', 'Panel jest dalej otwarty.'),
    'please_confirm': ('Please confirm', 'Potwierdź'),
    'ok': ('OK', 'OK'),
    'input': ('Input', 'Wprowadź wartość'),
    'pg_first': ('First', 'Pierwsza'),
    'pg_prev': ('Prev', 'Poprzednia'),
    'pg_next': ('Next', 'Następna'),
    'pg_last': ('Last', 'Ostatnia'),
    'pg_goto_title': ('Go to page (Enter)', 'Przejdź do strony (Enter)'),
    'pg_page_number': ('Page number', 'Numer strony'),
    'pg_page': ('Page', 'Strona'),
    'pg_of': ('of :n', 'z :n'),
    'pg_rows': ('· rows: :n', '· wiersze: :n'),
    'refreshing': ('Refreshing…', 'Odświeżanie…'),
    'show_more_of': ('Show more (:n left)', 'Pokaż więcej (zostało :n)'),
    'copied': ('Copied!', 'Skopiowano!'),
    'clipboard_unavailable': ('Clipboard not available', 'Schowek niedostępny'),
    'copy_link_title': ('Copy a link that opens this panel on this row', 'Kopiuj link, który otwiera ten panel na tym wierszu'),
    'copy_link': ('Copy link', 'Kopiuj link'),
    'admin_password': ('Admin password', 'Hasło administratora'),
    'leave_title': ('You are leaving this panel', 'Opuszczasz ten panel'),
    'leave_body': ('This link was written by somebody who uses this site, not by us. We have not checked where it goes and we are not responsible for what is there. Open it at your own risk.',
        'Ten link napisał ktoś z użytkowników tej strony, nie my. Nie sprawdzaliśmy, dokąd prowadzi, i nie odpowiadamy za to, co tam jest. Otwierasz go na własne ryzyko.'),
    'leave_stay': ('Stay here', 'Zostań tutaj'),
    'leave_open': ('Open anyway', 'Otwórz mimo to'),
    'ps_title': ('Open panel sessions', 'Otwarte sesje panelu'),
    'ps_end': ('End', 'Zakończ'),
    'ps_ended': ('The session is over.', 'Sesja zakończona.'),
    'ps_own': ('the panel\'s password', 'hasło panelu'),
    'ps_unknown': ('Unknown browser', 'Nieznana przeglądarka'),
    'ps_last': ('last active :date', 'ostatnio :date'),
    'ps_this': ('this session', 'ta sesja'),
    'ps_note_all': ('The panel is open here now. If you do not know a session, end it and change the password at once: a new password ends the others.',
        'Tu jest teraz otwarty panel. Jeśli nie znasz jakiejś sesji, zakończ ją i od razu zmień hasło: nowe hasło kończy pozostałe.'),
    'ps_note_mine': ('The panel is open here now through your account. If you do not know a session, end it and change your password at once: a new password ends the others.',
        'Tu jest teraz otwarty panel z Twojego konta. Jeśli nie znasz jakiejś sesji, zakończ ją i od razu zmień swoje hasło: nowe hasło kończy pozostałe.'),
    'never': ('never', 'nigdy'),
    'nothing_rejected': ('Nothing has been rejected.', 'Nic nie zostało odrzucone.'),
    'nothing_waiting': ('Nothing is waiting.', 'Nic nie czeka.'),
    'saved': ('Saved.', 'Zapisano.'),
    'of_named': (':what: :name', ':what: :name'),
    'save': ('Save', 'Zapisz'),
    'confirm_password': ('Confirm with the admin password.', 'Potwierdź hasłem administratora.'),
    'toast_undo': ('Undo', 'Cofnij'),
    'no_results': ('No results.', 'Brak wyników.'),
    'nothing_here': ('Nothing here yet.', 'Na razie nic tu nie ma.'),
    'clear_search': ('Clear the search', 'Wyczyść wyszukiwanie'),
    'toast_region': ('Notices', 'Powiadomienia'),
    'toast_close': ('Dismiss', 'Zamknij'),
    'sending': ('Sending…', 'Wysyłanie…'),
    'no_room': ('There is no room for this here: :max characters at most.', 'To się tu nie zmieści: najwyżej :max znaków.'),
    'net_timeout': ('The server is not answering. Try again.', 'Serwer nie odpowiada. Spróbuj ponownie.'),
    'net_too_large': ('This is too large to send.', 'To, co wysyłasz, jest za duże.'),
    'net_invalid': ('The server answered with something this page cannot read. Try again in a moment.',
        'Serwer odpowiedział czymś, czego strona nie umie odczytać. Spróbuj ponownie za chwilę.'),
    'pw_show': ('Show the password', 'Pokaż hasło'),
    'dow_1': ('Mon', 'pon'),
    'dow_2': ('Tue', 'wt'),
    'dow_3': ('Wed', 'śr'),
    'dow_4': ('Thu', 'czw'),
    'dow_5': ('Fri', 'pt'),
    'dow_6': ('Sat', 'sob'),
    'dow_7': ('Sun', 'niedz'),
    'paste_cut': ('Only :max characters fit here: the end of what you pasted is missing.',
        'Mieści się tu :max znaków, więc brakuje końca wklejonego tekstu.'),
})

add('js.err', {
    'accounts_disabled': ('Accounts are switched off on this site.', 'Konta są na tej stronie wyłączone.'),
    'already_on': ('The second factor is on already.', 'Drugi składnik jest już włączony.'),
    'bad_code': ('That code was not right. Check the time on your phone if it keeps failing.',
        'Ten kod był nieprawidłowy. Jeśli to się powtarza, sprawdź godzinę w telefonie.'),
    'disabled': ('This is switched off on this site.', 'Ta funkcja jest na tej stronie wyłączona.'),
    'forbidden': ('Your account cannot do this.', 'Twoje konto nie może tego zrobić.'),
    'no_permission': ('Your account cannot do this.', 'Twoje konto nie może tego zrobić.'),
    'no_setup': ('This setup has ended. Start again.', 'Ta konfiguracja się skończyła. Zacznij od nowa.'),
    'not_found': ('It is not there any more.', 'Tego już tu nie ma.'),
    'not_on': ('The second factor is off already.', 'Drugi składnik jest już wyłączony.'),
    'rate_limit': ('Too many attempts. Try again in :n min.', 'Za dużo prób. Spróbuj za :n min.'),
    'registration_disabled': ('New accounts cannot be made here now.', 'Nowych kont nie można teraz zakładać.'),
    'registration_unavailable': ('Making an account does not work at the moment. Write to the operator of the site.',
        'Zakładanie kont teraz nie działa. Napisz do operatora strony.'),
    'search_disabled': ('The search is switched off on this site.', 'Wyszukiwarka jest na tej stronie wyłączona.'),
    'setup_expired': ('This setup has ended. Start again.', 'Ta konfiguracja się skończyła. Zacznij od nowa.'),
    'twofa_disabled': ('This site does not offer a second factor.', 'Ta strona nie oferuje drugiego składnika.'),
    'unavailable': ('This does not work at the moment. Write to the operator of the site.', 'To teraz nie działa. Napisz do operatora strony.'),
    'login_required': ('Your session has ended. Sign in again.', 'Twoja sesja się skończyła. Zaloguj się jeszcze raz.'),
    'muted': ('You are silenced until :until and cannot write or upload anything until then. You can still read, and delete what is yours.',
        'Masz wyciszenie do :until i do tego czasu nie możesz nic pisać ani wgrywać. Czytać i usuwać swoje rzeczy możesz dalej.'),
    'muted_forever': ('You are silenced until a moderator lifts it, and cannot write or upload anything. You can still read, and delete what is yours.',
        'Masz wyciszenie do odwołania i nie możesz teraz nic pisać ani wgrywać. Czytać i usuwać swoje rzeczy możesz dalej.'),
})

add('js.drafts', {
    'ask': ('What you wrote here has not been sent.', 'Ten tekst nie został jeszcze wysłany.'),
    'ask_changes': ('The changes here are not saved.', 'Zmiany w tym oknie nie są zapisane.'),
    'keep': ('Keep writing', 'Pisz dalej'),
    'keep_changes': ('Go back', 'Wróć'),
    'lose': ('Discard', 'Porzuć'),
})

add('api.common', {
    'owner_only': ('Only the owner of the site can do that.', 'To może zrobić tylko właściciel strony.'),
    'no_right': ('Your account does not have the right to do that.', 'Twoje konto nie ma do tego prawa.'),
    'invalid_input': ('Invalid input', 'Nieprawidłowe dane wejściowe'),
    'invalid_id': ('Invalid ID', 'Nieprawidłowe ID'),
    'unknown_op': ('Unknown operation.', 'Nieznana operacja.'),
    'not_found': ('Not found', 'Nie znaleziono'),
    'invalid_hash': ('Invalid hash', 'Nieprawidłowy hash'),
    'saved': ('Saved.', 'Zapisano.'),
    'method_not_allowed': ('Method not allowed', 'Metoda niedozwolona'),
    'forbidden': ('Forbidden', 'Brak uprawnień'),
    'validation_failed': ('Validation failed', 'Walidacja nie powiodła się'),
    'unknown_error': ('unknown error', 'nieznany błąd'),
    'server_error_panel': ('Something went wrong, and part of this may already be done. The reason is in the PHP error log, under :ref.',
        'Coś poszło nie tak, a część mogła się już wykonać. Powód jest w dzienniku błędów PHP, pod kodem :ref.'),
    'server_error': ('Something went wrong on our side. Try again in a moment. Code: :ref',
        'Coś poszło nie tak po naszej stronie. Spróbuj ponownie za chwilę. Kod: :ref'),
    'captcha_failed': ('The CAPTCHA was not accepted. Try again.', 'CAPTCHA nie została przyjęta. Spróbuj ponownie.'),
})

add('api.helper', {
    'exec_disabled': ('PHP exec() is disabled on this server, so the panel cannot start its helpers.',
        'Funkcja exec() w PHP jest wyłączona na tym serwerze, więc panel nie uruchomi swoich pomocników.'),
    'silent': ('The helper did not answer.', 'Pomocnik nie odpowiedział.'),
    'no_json': ('The helper did not answer with JSON: :out', 'Pomocnik nie odpowiedział JSON-em: :out'),
    'no_output': ('The helper produced no output (exit :code). Check the sudoers rule.',
        'Pomocnik nie zwrócił żadnego wyjścia (kod :code). Sprawdź regułę sudoers.'),
    'exit_code': ('Helper exited with code :code', 'Pomocnik zakończył się z kodem :code'),
    'bad_command': ('The helper command contains characters that are not allowed.', 'Polecenie pomocnika zawiera niedozwolone znaki.'),
    'no_answer': ('the helper did not answer', 'pomocnik nie odpowiedział'),
})

add('api.csrf', {
    'invalid': ('This page was open for too long. Reload it and try again.', 'Strona była otwarta zbyt długo. Odśwież ją i spróbuj ponownie.'),
})

add('api', {
    'db_unavailable': ('The database is temporarily unavailable; try again in a minute.',
        'Baza danych jest chwilowo niedostępna; spróbuj ponownie za minutę.'),
    'db_restoring': ('A copy of the database is being put back; try again in a moment.', 'Trwa wczytywanie kopii bazy danych; spróbuj za chwilę.'),
})

add('api.ratelimit', {
    'health_dir': ('The rate-limit state cannot be written in :path — every per-address limit and the panel\'s sign-in lockout let everything through until it can. Make it writable for the web server\'s user.',
        'Stanu limitów nie da się zapisać w :path — każdy limit na adres i blokada logowania do panelu przepuszczają wszystko, dopóki to się nie uda. Daj użytkownikowi serwera WWW prawo zapisu.'),
    'health_bad': ('The rate-limit file :path could not be read and was set aside — its count started over. Delete it once you have looked at it; it goes by itself after a week.',
        'Pliku limitów :path nie dało się odczytać i został odłożony na bok — jego liczenie zaczęło się od nowa. Usuń go, gdy już go obejrzysz; sam zniknie po tygodniu.'),
    'health_file': ('The rate-limit file :path cannot be read or written (or is not a file) — its limit lets everything through until it can.',
        'Pliku limitów :path nie da się odczytać albo zapisać (albo nie jest plikiem) — jego limit przepuszcza wszystko, dopóki to się nie zmieni.'),
})

add('api.source', {
    'too_long': ('That link is too long: :max characters at most.', 'Ten link jest za długi: najwyżej :max znaków.'),
    'not_https': ('The link to the source has to start with https://', 'Link do źródła musi zaczynać się od https://'),
    'password': ('Remove the user name and the password from the link: everybody would see them.',
        'Usuń z linku nazwę użytkownika i hasło: zobaczyłby je każdy.'),
    'broken': ('That does not look like a working link.', 'To nie wygląda na działający link.'),
    'local': ('That link leads to the reader\'s own computer, not to a public page.',
        'Ten link prowadzi do komputera czytelnika, a nie do publicznej strony.'),
    'private': ('That is a private or reserved address: nobody outside your own network could open it.',
        'To adres prywatny albo zastrzeżony: nikt spoza Twojej sieci go nie otworzy.'),
    'no_domain': ('There is no domain in that address. Did you mean a public page?',
        'W tym adresie brakuje domeny. Czy chodziło o publiczną stronę?'),
})

add('api.check', {
    'invalid_info_hash': ('Invalid info hash', 'Nieprawidłowy info hash'),
    'too_many_lookups': ('Too many lookups. Please wait a while and try again.', 'Za dużo zapytań. Odczekaj chwilę i spróbuj ponownie.'),
})

add('api.notifications', {
    'no_ids': ('No ids', 'Brak identyfikatorów'),
})

add('tz', {
    'region_africa': ('Africa', 'Afryka'),
    'region_america': ('America', 'Ameryka'),
    'region_antarctica': ('Antarctica', 'Antarktyda'),
    'region_arctic': ('Arctic', 'Arktyka'),
    'region_asia': ('Asia', 'Azja'),
    'region_atlantic': ('Atlantic', 'Atlantyk'),
    'region_australia': ('Australia', 'Australia'),
    'region_europe': ('Europe', 'Europa'),
    'region_indian': ('Indian', 'Ocean Indyjski'),
    'region_other': ('Other', 'Inne'),
    'region_pacific': ('Pacific', 'Pacyfik'),
})
