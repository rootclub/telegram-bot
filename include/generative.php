<?php
/**
 * Interruttore generale delle funzionalità generative.
 *
 * Spento, il bot resta quello deterministico: ordini/pappatoie, eventi, menù,
 * /help, /info, /regole. Sparisce tutto ciò che passa da un modello — dispatcher
 * e sub-agenti, vision sulle immagini in arrivo, TTS, suggerimento comandi,
 * "porto al root", i comandi di prova /saluto e /dj.
 *
 * Perché un solo flag e non un flag per feature: le funzioni generative
 * condividono una sola risorsa (la GPU dietro QBert), quindi il caso reale è
 * "acceso tutto" o "spento tutto". Un flag per feature sarebbe una matrice di
 * stati che nessuno userebbe e che nessuno terrebbe coerente.
 *
 * Due livelli, in questo ordine:
 *   1. bot_state['generative_enabled'] — comando /ai, ha la precedenza
 *   2. costante GENERATIVE_ENABLED in config.php — il default
 * Se non è definita né l'una né l'altra si resta SPENTI. Il default è spento e la
 * regola vale fino in fondo: "acceso" deve essere una decisione scritta da qualche
 * parte, non il risultato di una costante che manca. Riaccendere è un /ai on.
 */

/**
 * @return bool true se le funzioni generative sono attive
 */
function generativeEnabled(): bool {
    if (isset($GLOBALS['__generative_enabled'])) {
        return $GLOBALS['__generative_enabled'];
    }

    $stato = defined('GENERATIVE_ENABLED') ? (bool)GENERATIVE_ENABLED : false;

    // L'override runtime vive nel DB perché config.php non è deployabile: senza
    // questo, spegnere significherebbe collegarsi al server ed editare a mano.
    global $db;
    if (isset($db) && $db instanceof SQLite3) {
        $row = @$db->querySingle("SELECT value FROM bot_state WHERE key = 'generative_enabled'", true);
        if (is_array($row) && isset($row['value']) && trim((string)$row['value']) !== '') {
            $stato = in_array(strtolower(trim((string)$row['value'])), ['1', 'true', 'on', 'si', 'sì'], true);
        }
    }

    $GLOBALS['__generative_enabled'] = $stato;
    return $stato;
}

/**
 * Scrive l'override runtime. Il registro degli agenti è già memoizzato per la
 * durata della richiesta, quindi l'effetto pieno si vede dal messaggio dopo.
 */
function generativeSetEnabled(bool $on): void {
    global $db;
    $stmt = $db->prepare("INSERT OR REPLACE INTO bot_state (key, value, updated_at)
                          VALUES ('generative_enabled', :value, :time)");
    $stmt->bindValue(':value', $on ? '1' : '0', SQLITE3_TEXT);
    $stmt->bindValue(':time', time(), SQLITE3_INTEGER);
    $stmt->execute();

    $GLOBALS['__generative_enabled'] = $on;
    logLine('debug', '[generative] interruttore -> ' . ($on ? 'ON' : 'OFF'));
}

/**
 * Il TTS è una voce clonata su GPU: segue l'interruttore generale, oltre al
 * suo TTS_ENABLED storico.
 */
function ttsEnabled(): bool {
    if (defined('TTS_ENABLED') && !TTS_ENABLED) {
        return false;
    }
    return generativeEnabled();
}

/**
 * Risposta unica per chi invoca una funzione spenta. Serve che il bot dica
 * qualcosa — un comando che tace si legge come bot rotto — ma la battuta da sola
 * fa più effetto dell'elenco di cosa resta acceso: quello è compito di /help.
 */
function generativeOffMessage(): string {
    return "Giro giro tooonnnnddddooooo....";
}

/**
 * Comando /ai [on|off] — stato dell'interruttore e sua commutazione (solo admin).
 *
 * Non è un sub-agente proprio perché deve funzionare anche a interruttore spento,
 * quando il registro degli agenti è vuoto: sarebbe l'unico interruttore che si
 * spegne da solo e non si riaccende più.
 *
 * L'amministrazione si verifica sempre contro MAIN_GROUP_ID, non contro la chat
 * corrente: in privato nessuno è amministratore, e il controllo negherebbe sempre.
 */
function _interruttore_ai(string $arg, int $userId): string {
    $stato = generativeEnabled();
    $arg = strtolower(trim($arg));

    if ($arg === '') {
        return "Funzioni AI: " . ($stato ? "ACCESE" : "SPENTE") . "\nPer cambiare: /ai on oppure /ai off (solo admin).";
    }

    $accendi = in_array($arg, ['on', '1', 'acceso', 'accendi', 'si', 'sì'], true);
    $spegni  = in_array($arg, ['off', '0', 'spento', 'spegni', 'no'], true);
    if (!$accendi && !$spegni) {
        return "Non ho capito: /ai on oppure /ai off.";
    }

    $gruppo = defined('MAIN_GROUP_ID') ? MAIN_GROUP_ID : null;
    if ($gruppo === null || !function_exists('isAdmin') || !isAdmin($gruppo, $userId)) {
        return "L'interruttore delle funzioni AI lo girano solo gli admin del gruppo.";
    }

    if ($accendi === $stato) {
        return "Erano già " . ($stato ? "accese" : "spente") . ", non ho toccato niente.";
    }

    generativeSetEnabled($accendi);

    return $accendi
        ? "Funzioni AI riaccese. Torno a chiacchierare, generare e cantare."
        : "Funzioni AI spente. Restano ordini, eventi e menù: la parte che non ha bisogno della GPU.";
}
?>
