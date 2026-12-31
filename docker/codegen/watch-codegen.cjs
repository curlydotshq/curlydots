const { spawn } = require('node:child_process');
const { execSync } = require('node:child_process');

let chokidar;
try {
  chokidar = require('chokidar');
} catch {
  const globalRoot = execSync('npm root -g', { encoding: 'utf8' }).trim();
  chokidar = require(`${globalRoot}/chokidar`);
}

const WATCH_GLOBS = [
  'app/**',
  'routes/**',
  'config/**',
  'composer.json',
  'frontend/orval.config.ts',
  'frontend/src/orvalKyFetch.ts',
  'frontend/src/orvalOpenApiTransformer.ts',
];

const IGNORED_GLOBS = [
  'vendor/**',
  '**/node_modules/**',
  '.git/**',
  'storage/**',
  'bootstrap/cache/**',
  'resources/api/openapi.json',
  'frontend/src/api/**',
];

const DEBOUNCE_MS = 5000;

const runCommand = (command, args) => {
  return new Promise((resolve) => {
    const child = spawn(command, args, {
      cwd: '/app',
      stdio: 'inherit',
    });

    child.on('close', (code) => {
      resolve(code ?? 1);
    });

    child.on('error', () => {
      resolve(1);
    });
  });
};

const runPipeline = async () => {
  const typeGenerateExit = await runCommand('php', ['artisan', 'type:generate', '--no-interaction']);
  if (typeGenerateExit !== 0) {
    return typeGenerateExit;
  }

  return await runCommand('npm', ['--prefix', 'frontend', 'run', 'orval']);
};

let timer = null;
let running = false;
let queued = false;

const schedule = () => {
  if (running) {
    queued = true;
    return;
  }

  if (timer) {
    clearTimeout(timer);
  }

  timer = setTimeout(async () => {
    timer = null;
    running = true;

    process.stdout.write('[codegen] Running pipeline\n');
    const exitCode = await runPipeline();

    if (exitCode !== 0) {
      process.stderr.write(`[codegen] Pipeline failed (exit ${exitCode}); watcher will continue\n`);
    }

    running = false;

    if (queued) {
      queued = false;
      schedule();
    }
  }, DEBOUNCE_MS);
};

const start = async () => {
  process.stdout.write('[codegen] Initial run\n');
  const initialExitCode = await runPipeline();
  if (initialExitCode !== 0) {
    process.stderr.write(`[codegen] Initial pipeline failed (exit ${initialExitCode}); watcher will continue\n`);
  }

  const watcher = chokidar.watch(WATCH_GLOBS, {
    cwd: '/app',
    ignoreInitial: true,
    ignored: IGNORED_GLOBS,
    awaitWriteFinish: {
      stabilityThreshold: 200,
      pollInterval: 100,
    },
  });

  watcher.on('all', (_event, path) => {
    process.stdout.write(`[codegen] Change detected: ${path}\n`);
    schedule();
  });

  watcher.on('error', (error) => {
    process.stderr.write(`[codegen] Watcher error: ${String(error)}\n`);
  });

  process.stdout.write('[codegen] Watching for changes...\n');
};

start().catch((error) => {
  process.stderr.write(`[codegen] Fatal error: ${String(error)}\n`);
  process.exitCode = 1;
});
