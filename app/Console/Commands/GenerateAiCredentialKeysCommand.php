<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GenerateAiCredentialKeysCommand extends Command
{
    private const FILES = [
        'master.key' => 'AI_CREDENTIALS_MASTER_KEY_FILE, for web and worker processes',
        'sealing-public.key' => 'AI_CREDENTIALS_SEALING_PUBLIC_KEY, for web and worker processes',
        'sealing-private.key' => 'AI_CREDENTIALS_SEALING_PRIVATE_KEY_FILE, for worker processes only',
        'edge-secret' => 'AI_CREDENTIALS_EDGE_SECRET_FILE, and the value the edge sends in the edge secret header',
    ];

    /**
     * @var string
     */
    protected $signature = 'ai-credentials:generate-keys {directory : Where the key files are written, for example a tmpfs mount you load into the secret store from}';

    /**
     * @var string
     */
    protected $description = 'Generate the master key, the sealing key pair and the edge secret that protect team AI provider keys. Writes owner-readable files and prints no key material';

    public function handle(): int
    {
        $directory = rtrim((string) $this->argument('directory'), '/');

        if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
            $this->error("The directory [{$directory}] cannot be created.");

            return self::FAILURE;
        }

        foreach (array_keys(self::FILES) as $file) {
            if (file_exists("{$directory}/{$file}")) {
                $this->error("[{$directory}/{$file}] already exists. Nothing was written; existing keys are never overwritten.");

                return self::FAILURE;
            }
        }

        $keyPair = sodium_crypto_box_keypair();

        $contents = [
            'master.key' => base64_encode(random_bytes(32)),
            'sealing-public.key' => base64_encode(sodium_crypto_box_publickey($keyPair)),
            'sealing-private.key' => base64_encode($keyPair),
            'edge-secret' => bin2hex(random_bytes(32)),
        ];

        $previousMask = umask(0077);

        try {
            foreach ($contents as $file => $value) {
                if (file_put_contents("{$directory}/{$file}", $value.PHP_EOL) === false) {
                    $this->error("[{$directory}/{$file}] could not be written.");

                    return self::FAILURE;
                }

                chmod("{$directory}/{$file}", 0600);
            }
        } finally {
            umask($previousMask);
            sodium_memzero($keyPair);
        }

        $this->info("Wrote the key files to [{$directory}], readable by this user only:");

        foreach (self::FILES as $file => $purpose) {
            $this->line("  {$file}: {$purpose}");
        }

        $this->line('Load them into the secret store, then delete the files. Nothing was printed or saved anywhere else.');

        return self::SUCCESS;
    }
}
