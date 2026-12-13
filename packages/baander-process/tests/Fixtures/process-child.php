<?php

declare(strict_types=1);

$argv = $_SERVER['argv'];

switch ($argv[1]) {
    case 'echo':
        echo json_encode(
            ['argv' => array_slice($argv, 2), 'cwd' => getcwd(), 'env' => getenv('BAANDER_PROCESS_TEST')],
            JSON_THROW_ON_ERROR,
        );
        fwrite(STDERR, 'diagnostic');
        exit(7);
    case 'large':
        for ($i = 0; $i < 2048; ++$i) {
            fwrite(STDOUT, str_repeat('o', 8192));
            fwrite(STDERR, str_repeat('e', 8192));
        }
        break;
    case 'streams':
        for ($i = 0; $i < 256; ++$i) {
            fwrite(STDOUT, str_repeat('o', 8192));
            fwrite(STDERR, str_repeat('e', 8192));
        }
        echo hash('xxh3', stream_get_contents(STDIN));
        break;
    case 'sleep':
        if (isset($argv[2])) {
            file_put_contents($argv[2], 'ready');
        }
        usleep(30_000_000);
        break;
    case 'descendant':
        $child = proc_open([PHP_BINARY, __FILE__, 'sleep'], [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        echo proc_get_status($child)['pid'], "\n";
        fflush(STDOUT);
        // Avoid proc_close waiting for the descendant: terminate this direct child immediately.
        exit(0);
    case 'stubborn-descendant':
        $child = proc_open(
            ['bash', '-c', 'trap "" TERM; echo ready; exec sleep 30'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        fgets($pipes[1]);
        echo json_encode(['descendant' => proc_get_status($child)['pid'], 'exited' => hrtime(true)], JSON_THROW_ON_ERROR);
        exit(0);
    case 'leader-thread-exits-first':
        // The main thread leaves through pthread_exit while a second thread runs usleep.
        // /proc then shows the leader in state Z, as during a multithreaded exit_group,
        // although the process exits, with status 0, only when the second thread returns.
        // A process inside exit_group takes no further signals; ignoring SIGTERM models that.
        // libc's signal() does it without pcntl, which the tooling image does not load:
        // SIGTERM is 15 and SIG_IGN is the handler address 1 on Linux.
        $libc = FFI::cdef(<<<'C'
            void *signal(int number, void *handler);
            int pthread_create(unsigned long *thread, void *attributes, void *start, unsigned long argument);
            void pthread_exit(void *value);
            void *dlsym(void *handle, const char *symbol);
            C);
        $ignore = 1;
        $libc->signal(15, $libc->cast('void *', $ignore));
        $thread = $libc->new('unsigned long');
        $libc->pthread_create(FFI::addr($thread), null, $libc->dlsym(null, 'usleep'), 300_000);
        echo json_encode(['leaderExited' => hrtime(true)], JSON_THROW_ON_ERROR);
        $libc->pthread_exit(null);
        break;
    case 'zombie-member':
        $child = proc_open(
            ['bash', '-c', 'head -c1 <&3 >/dev/null & echo "$!"; exec setsid sleep 30'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'r']],
            $pipes,
        );
        // The member blocks on descriptor 3 while its parent leaves this process group
        // through setsid and execs sleep, which never reaps it. Releasing the member
        // then leaves a zombie in this group whose parent stays alive outside it.
        $parent = proc_get_status($child)['pid'];
        $member = (int) fgets($pipes[1]);
        // Fields after comm are state, parent PID and process group.
        $fields = static function (int $pid): array {
            $line = (string) file_get_contents('/proc/' . $pid . '/stat');
            return explode(' ', substr($line, (int) strrpos($line, ')') + 2), 4);
        };
        while ($fields($parent)[2] === (string) getmypid()) {
            usleep(1000);
        }
        fwrite($pipes[3], 'x');
        while ($fields($member)[0] !== 'Z') {
            usleep(1000);
        }
        echo json_encode(['group' => getmypid(), 'member' => $member, 'parent' => $parent, 'exited' => hrtime(true)], JSON_THROW_ON_ERROR);
        exit(0);
}
