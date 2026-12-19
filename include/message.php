<?php

/**
 * Controlla se un messaggio è un duplicato recente dallo stesso utente.
 * @param int $userId ID utente
 * @param string $text Testo del messaggio
 * @param int $windowSeconds Finestra temporale in secondi (default 60)
 * @return bool true se è un duplicato, false altrimenti
 */
function isDuplicateMessage($userId, $text, $windowSeconds = 60) {
    global $db;

    $messageHash = md5($text);
    $cutoff = time() - $windowSeconds;

    $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM message_dedup
                          WHERE user_id = :user_id
                          AND message_hash = :hash
                          AND timestamp > :cutoff");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':hash', $messageHash, SQLITE3_TEXT);
    $stmt->bindValue(':cutoff', $cutoff, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);

    return ($row['cnt'] > 0);
}

/**
 * Registra un messaggio per il controllo duplicati.
 */
function recordMessage($userId, $text) {
    global $db;

    $messageHash = md5($text);

    $stmt = $db->prepare("INSERT INTO message_dedup (user_id, message_hash, timestamp)
                          VALUES (:user_id, :hash, :timestamp)");
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':hash', $messageHash, SQLITE3_TEXT);
    $stmt->bindValue(':timestamp', time(), SQLITE3_INTEGER);
    $stmt->execute();
}

function sendPrivateResponse($userId, $text, $chatId = null) {
    $options = [];
    if (ttsEnabled()) {
        $options['reply_markup'] = json_encode([
            'inline_keyboard' => [[
                ['text' => "\xF0\x9F\x94\x8A Ascolta", 'callback_data' => 'tts']
            ]]
        ]);
    }
    $privateChat = sendTelegramMessage($userId, $text, $options);

    if (!$privateChat['ok']) {
        error_log("Failed to send private message to user $userId: err=" . ($privateChat['error_code'] ?? '?') . " desc=" . ($privateChat['description'] ?? ''));

        // Fallback: se abbiamo l'ID del gruppo, informiamo l'utente lì
        if ($chatId) {
            $groupMessage = sendTelegramMessage($chatId, "Non sono riuscito a inviarti un messaggio privato. Per favore, avvia una chat con me cliccando su @rootbotbot e poi su 'Avvia', quindi riprova.");
            if (!$groupMessage['ok']) {
                error_log("Failed to send group message to chat $chatId: err=" . ($groupMessage['error_code'] ?? '?'));
            }
        }
        return false;
    }
    return true;
}

function processMessage($message) {
    $chatID = $message['chat']['id'];
    $text = $message['text'] ?? '';
    // Normalizza in minuscolo SOLO il token-comando iniziale (es. "/Menu Pizzeria"
    // -> "/menu Pizzeria"), preservando gli argomenti che possono essere
    // case-sensitive. Cosi' /MENU, /Menu, /menu sono tutti equivalenti.
    if ($text !== '' && $text[0] === '/') {
        $text = preg_replace_callback(
            '/^(\/\S+)/u',
            fn($m) => mb_strtolower($m[1], 'UTF-8'),
            $text
        );
    }
    $caption = $message['caption'] ?? '';  // Caption per immagini/documenti
    $chatType = $message['chat']['type'];
    $fromId = $message['from']['id'];
    $firstName = $message['from']['first_name'] ?? 'Utente';
    $response = null;

    // Filtro anti-spam: ignora messaggi duplicati dallo stesso utente
    if (!empty($text) && isDuplicateMessage($fromId, $text)) {
        error_log("Messaggio duplicato ignorato da utente $fromId: " . substr($text, 0, 50));
        return;
    }
    // Registra il messaggio per futuri controlli duplicati
    if (!empty($text)) {
        recordMessage($fromId, $text);
    }

    // Pulisci stati utente scaduti (timeout 10 minuti)
    cleanupExpiredUserStates();

    // Controlla se è un reply a un messaggio del bot
    $isReplyToBot = false;
    if (isset($message['reply_to_message']['from']['username']) &&
        $message['reply_to_message']['from']['username'] === 'rootbotbot') {
        $isReplyToBot = true;
    }

    // Gestione input multi-step per eventi
    // handleEventCreation/handleEventModification ritornano TelegramHtml (tag HTML
    // intenzionali) o string plain; il wrapper setta parse_mode=HTML automaticamente
    // nel primo caso e gestisce retry reply_to + plain fallback.
    $eventResponse = handleEventInput($message);
    if ($eventResponse !== null) {
        sendTelegramMessage($chatID, $eventResponse, [
            'reply_to_message_id' => $message['message_id'],
        ]);
        return;
    }

    // Slash commands dichiarati dagli agenti (plug-and-play: se l'agente viene
    // rimosso, il suo comando sparisce automaticamente).
    if (!empty($text) && strpos($text, '/') === 0) {
        $agentCmdCtx = [
            'chatID' => $chatID,
            'chatType' => $chatType,
            'message' => $text,
            'userName' => $firstName,
            'fromId' => $fromId,
            'firstName' => $firstName,
            'messageId' => $message['message_id'],
        ];
        $agentCmdResult = dispatchAgentCommand($text, $agentCmdCtx);
        if ($agentCmdResult !== null) {
            if (!empty($agentCmdResult['response'])) {
                $payload = $agentCmdResult['response'] instanceof TelegramHtml
                    ? $agentCmdResult['response']
                    : new TelegramHtml((string)$agentCmdResult['response']);
                $options = [];
                if (ttsEnabled()) {
                    $options['reply_markup'] = json_encode([
                        'inline_keyboard' => [[
                            ['text' => "\xF0\x9F\x94\x8A Ascolta", 'callback_data' => 'tts']
                        ]]
                    ]);
                }
                if ($chatType !== 'private') {
                    $options['reply_to_message_id'] = $message['message_id'];
                }
                sendTelegramMessage($chatID, $payload, $options);
            }
            return;
        }
    }

    // /stats e la classifica delle imprecazioni sono stati rimossi: il conteggio
    // stava su un match per sottostringa che sbagliava di continuo, e la versione
    // via LLM, provata sui messaggi veri del gruppo, proponeva come parolacce
    // "lavoro", "non", "civile" e "gay". Per una classifica che mette in fila
    // persone vere quella precisione non basta, e portarla al livello richiesto
    // significava una coda di approvazione dei termini da curare a mano: troppo
    // lavoro per una goliardata.
    //$profanity_response = handle_profanity($message);
    $profanity_response = null;
    if ($profanity_response !== null) {
        $response = $profanity_response;

    } elseif (preg_match('/^\/ai(?:@rootbotbot)?(?:\s+(\S+))?\s*$/ui', $text, $aiSwitchMatch)) {
        $response = _interruttore_ai($aiSwitchMatch[1] ?? '', $fromId);

    // Il "porto al root" è due chiamate al modello (classificazione + generazione):
    // segue l'interruttore. Il controllo sta qui e non dentro l'handler perché così
    // il messaggio prosegue lungo la catena invece di essere ingoiato da questo ramo.
    } elseif (generativeEnabled() && is_porto_al_root($text)) {
        $response = handle_porto_al_root($message);

    }elseif ($text == '/start' || $text == '/start@rootbotbot') {
        $response = _start($chatType);
        
    } elseif ($text == '/help' || $text == '/help@rootbotbot' || $text == '/?'  | $text == '/comandi' || $text == '/aiuto') {
        $response = _help();
        
    } elseif ($text == '/info' || $text == '/info@rootbotbot') {
        $response = _info($chatID, $chatType);
        
    } elseif ($text == '/regole' || $text == '/regole@rootbotbot') {
        $response = _regole();
        
    } elseif (strpos($text, '/mangerebbe') === 0) {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _mangerebbe($text, $fromId, $userName, $chatID, $message);

    } elseif (strpos($text, '/mangerei') === 0 || strpos($text, '/mangarei') === 0 || strpos($text, '/mangierei') === 0 ) {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _mangerei($text, $fromId, $userName, $chatID);
        
    } elseif ($text == '/lista' || $text == '/lista@rootbotbot') {
        $response = _lista();
        
    } elseif ($text == '/ordino' || $text == '/ordino@rootbotbot') {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _ordino($fromId, $userName);
        
    } elseif (strpos($text, '/ordina') === 0) {
        $response = _ordina($text, $chatID);
        
    } elseif ($text == '/ritiro' || $text == '/ritiro@rootbotbot') {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _ritiro($fromId, $userName);
        
    } elseif (strpos($text, '/ritira') === 0) {
        $response = _ritira($text, $chatID);
        
    }elseif ($text == '/elenco_asporto' || $text == '/elenco_asporto@rootbotbot') {
    	$response = elenco_pappatoie($chatID);
    	
    } elseif ($text == '/asporto' || $text == '/asporto@rootbotbot') {
        $response = _pappatoia($chatID);
        
    } elseif (strpos($text, '/nuovo_asporto') === 0) {
        $response = nuova_pappatoia($chatID, $message['message_id'], $text);
        
    } elseif (strpos($text, '/menu') === 0) {
            $response = menu($text, $chatID, $message['from']['id'], $message['message_id']);
    
    }elseif ($text == '/nuovo_menu' || $text == '/nuovo_menu@rootbotbot') {
        $response = nuovo_menu($chatID, $fromId);
        
    } elseif ($text == '/fine' || $text == '/fine@rootbotbot') {
        $response = finish_adding_images($chatID);

    } elseif ($text == '/evento' || $text == '/evento@rootbotbot') {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _evento($chatID, $fromId, $userName, $chatType);

    } elseif (preg_match('#^/evento(?:@rootbotbot)?\s+\S#', $text)) {
        $response = "/evento non vuole argomenti, te li chiedo io.";

    } elseif ($text == '/partecipo' || $text == '/partecipo@rootbotbot') {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _partecipo($chatID, $fromId, $userName);

    } elseif ($text == '/partecipanti' || $text == '/partecipanti@rootbotbot') {
        $response = _partecipanti($chatID);

    } elseif ($text == '/modifica_evento' || $text == '/modifica_evento@rootbotbot') {
        $response = _modifica_evento($chatID, $fromId, $chatType);

    } elseif ($text == '/chiudi_evento' || $text == '/chiudi_evento@rootbotbot') {
        $response = _chiudi_evento($chatID, $fromId, $chatType);

    } elseif (strpos($text, '/ospite') === 0) {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _ospite($text, $chatID, $fromId, $userName);

    } elseif ($text == '/annullo_ospite' || $text == '/annullo_ospite@rootbotbot') {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _annullo_ospite($chatID, $fromId, $userName);

    } elseif ($text == '/annullo' || $text == '/annullo@rootbotbot') {
        $userName = $message['from']['first_name'] . ' ' . ($message['from']['last_name'] ?? '');
        $response = _annullo_smart($chatID, $fromId, $userName);
        
    } elseif (isset($message['photo'])) {
        // Le immagini con menzione/privato sono già gestite in bot.php (invio descrizione)
        // Qui gestiamo solo il caso normale (es. salvataggio per pappatoie)
        $response = handle_image($message);

    } elseif (isset($message['document']) && isImageDocument($message['document'])) {
        // L'utente ha inviato un'immagine come file (senza compressione)
        // La risposta con descrizione è gestita in bot.php
        $response = handleDocumentImage($message);

    } elseif (isset($message['document']) && !isImageDocument($message['document'])) {
        // L'utente ha inviato un file non-immagine (PDF, ecc.)
        $response = handleNonImageDocument($message);

    } elseif ($text == '/elimina_asporto') {
        $response = elimina_pappatoia($chatID, $fromId);

    // Dispatcher modulare: menzione bot, reply al bot, o chat privata
    } elseif (preg_match('/@rootbotbot\b/', $text) || preg_match('/@rootbot\b/', $text) || preg_match('/@root\b/', $text) || preg_match('/@bot\b/', $text) || preg_match('/\brootbotbot\b/i', $text) || preg_match('/\brootbot\b/i', $text) || $isReplyToBot || ($chatType == 'private' && !empty($text) && !preg_match('/^\//', $text))) {
        $messageContext = [
            'chatID' => $chatID,
            'chatType' => $chatType,
            'message' => $text,
            'userName' => $firstName,
            'fromId' => $fromId,
            'firstName' => $firstName,
            'messageId' => $message['message_id'],
            'raw' => $message,
        ];
        dispatchIntent($text, $messageContext);
        return;

    } elseif (generativeEnabled() && preg_match('/^\/saluto(?:@rootbotbot)?(?:\s+-(\d+))?$/', $text, $salutoMatches)) {
        // Comando sperimentale - output in chat privata
        // Supporta /saluto, /saluto -1 (ieri), /saluto -2 (altroieri), ecc.
        $daysAgo = isset($salutoMatches[1]) ? (int)$salutoMatches[1] : 0;

        // Lock anti-retry: evita elaborazioni multiple simultanee
        $lockFile = __DIR__ . '/../saluto.lock';
        $lockTimeout = 300; // 5 minuti massimo per elaborazione

        if (file_exists($lockFile)) {
            $lockTime = (int)file_get_contents($lockFile);
            if (time() - $lockTime < $lockTimeout) {
                // Richiesta già in elaborazione, ignora silenziosamente
                return;
            }
        }

        // Crea il lock
        file_put_contents($lockFile, time());

        // Se in chat privata, usa l'ID del gruppo principale per i test
        $targetGroupId = ($chatType == 'private') ? -1001402757977 : $chatID;
        $saluto = _saluto($targetGroupId, $daysAgo);

        // Rilascia il lock
        @unlink($lockFile);

        // Se siamo in privato non serve il fallback, se siamo in gruppo sì
        $fallbackChatId = ($chatType == 'private') ? null : $chatID;
        sendPrivateResponse($fromId, $saluto, $fallbackChatId);
        return; // Nessuna risposta nel gruppo

    } elseif (generativeEnabled() && preg_match('/^\/dj(?:@rootbotbot)?(?:\s+-(\d+))?$/', $text, $djMatches)) {
        // Comando sperimentale DJ - output in chat privata
        // Supporta /dj, /dj -1 (1 ora fa), /dj -2 (2 ore fa), ecc.
        $hoursAgo = isset($djMatches[1]) ? (int)$djMatches[1] : 0;

        // Lock anti-retry
        $lockFile = __DIR__ . '/../dj.lock';
        $lockTimeout = 180; // 3 minuti

        if (file_exists($lockFile)) {
            $lockTime = (int)file_get_contents($lockFile);
            if (time() - $lockTime < $lockTimeout) {
                return;
            }
        }

        file_put_contents($lockFile, time());

        // Se in chat privata, usa l'ID del gruppo principale
        $targetGroupId = ($chatType == 'private') ? -1001402757977 : $chatID;
        // explain=true: se il DJ decide di tacere, il comando manuale mostra il
        // motivo invece di non rispondere nulla (serve a tarare i gate).
        $djMessage = _dj($targetGroupId, $hoursAgo, true);

        @unlink($lockFile);

        $fallbackChatId = ($chatType == 'private') ? null : $chatID;
        sendPrivateResponse($fromId, $djMessage, $fallbackChatId);
        return;

    } elseif (strpos($text, '/') === 0) {
        $response = _suggerisci_comando($text, $chatID);
    }


    // Invia la risposta solo se è stata impostata
    if ($response !== null) {
        // Gli handler producono già output "fidato" con parse_mode=HTML (alcuni
        // usano tag intenzionali, altri no). Wrappare in TelegramHtml preserva
        // il comportamento storico: niente escape automatico, il wrapper fa
        // solo retry (reply_to mancante, parse entities, 429) + truncation.
        // TODO: audit handler per handler per distinguere HTML-trusted vs plain
        // (es. _suggerisci_comando ritorna output LLM, andrebbe string plain).
        $payload = $response instanceof TelegramHtml ? $response : new TelegramHtml((string)$response);
        $options = [];
        if (ttsEnabled()) {
            $options['reply_markup'] = json_encode([
                'inline_keyboard' => [[
                    ['text' => "\xF0\x9F\x94\x8A Ascolta", 'callback_data' => 'tts']
                ]]
            ]);
        }
        if ($chatType !== 'private') {
            $options['reply_to_message_id'] = $message['message_id'];
        }

        sendTelegramMessage($chatID, $payload, $options);
    }
}
?>
