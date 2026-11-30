<?php

// Stands in for `sh4objtest worker`: passes every work item it's sent,
// except die.php, which it exits on without a word.
while (($line = fgets(STDIN)) !== false) {
    $message = json_decode($line, true);
    if ($message['type'] === 'shutdown') {
        break;
    }

    if ($message['testFile'] === 'die.php') {
        exit(3);
    }

    fwrite(STDOUT, json_encode([
        'type' => 'file_result',
        'testFile' => $message['testFile'],
        'objectFile' => $message['objectFile'],
        'success' => true,
        'tests' => [['name' => $message['testFile'], 'status' => 'pass', 'message' => '']],
        'coverage' => null,
    ]) . "\n");
    fflush(STDOUT);
}
