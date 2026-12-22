// Opens the plugin in a real WordPress Playground (WordPress on SQLite) the way a pull request preview does: the
// committed blueprint installs the release zip, then every Parish Intake screen must load without an error (#258).
import { runCLI } from '@wp-playground/cli';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const zip = process.argv[2] ?? join(root, 'dist', 'adct-parish-intake.zip');
const vfsZip = '/tmp/adct-parish-intake.zip';
const vfsTests = '/tmp/adct-tests';

if (!existsSync(zip)) {
  throw new Error(`Build the release zip first: ${zip} does not exist.`);
}

const blueprint = JSON.parse(readFileSync(join(root, '.github', 'playground', 'blueprint.json'), 'utf8'));
const install = blueprint.steps.find((step) => step.step === 'installPlugin');
if (install?.pluginData?.resource !== 'url' || !blueprint.landingPage?.startsWith('/wp-admin/')) {
  throw new Error('The preview blueprint no longer installs the zip from a URL or opens an admin page.');
}
// The only change to the blueprint: the zip comes from this checkout, not from the published artifact.
install.pluginData = { resource: 'vfs', path: vfsZip };

const cli = await runCLI({
  command: 'server',
  port: 0,
  workers: 1,
  verbosity: 'quiet',
  php: blueprint.preferredVersions.php,
  wp: blueprint.preferredVersions.wp,
  blueprint,
  mount: [
    { hostPath: zip, vfsPath: vfsZip },
    { hostPath: join(root, 'tests', 'Integration'), vfsPath: vfsTests },
  ],
});

/** Runs PHP inside the site and returns the JSON it prints last; a PHP error or other output fails the check. */
async function php(code) {
  const result = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` });
  try {
    return JSON.parse(result.text);
  } catch {
    throw new Error(`PHP in Playground failed:\n${result.text}\n${result.errors ?? ''}`.slice(0, 4000));
  }
}

const problems = [];

try {
  const database = await php('global $wpdb; echo json_encode(get_class($wpdb));');
  if (database !== 'WP_SQLite_DB') {
    problems.push(`Playground ran on ${database}, so SQLite was not tested.`);
  }

  // Playground signs the blueprint's user in on the first request and redirects back, so keep its cookies.
  const cookies = new Map();
  const open = async (path) => {
    let url = new URL(path, cli.serverUrl);
    let response;
    for (let hop = 0; hop < 5; hop += 1) {
      response = await fetch(url, { headers: { cookie: [...cookies].map((pair) => pair.join('=')).join('; ') }, redirect: 'manual' });
      for (const cookie of response.headers.getSetCookie()) {
        const [, name, value] = /^([^=]+)=([^;]*)/.exec(cookie);
        cookies.set(name, value);
      }
      if (!response.headers.has('location')) {
        break;
      }
      url = new URL(response.headers.get('location'), url);
    }
    const html = await response.text();
    const bad = /critical error|Fatal error|WordPress database error|class="wpdberror"/i.exec(html);
    if (response.status !== 200 || bad || !html.includes('id="wpadminbar"') || !url.href.endsWith(path)) {
      problems.push(`${path}: HTTP ${response.status} at ${url.pathname}${bad ? `, page says "${bad[0]}"` : ''}.`);
    }
    return html;
  };

  // The landing page, then every screen its own menu links to.
  const landing = await open(blueprint.landingPage);
  const screens = [...new Set([...landing.matchAll(/admin\.php\?page=(adct-parish-intake[a-z-]*)/g)].map((match) => match[1]))];
  for (const wanted of ['adct-parish-intake-manual-parser', 'adct-parish-intake-review', 'adct-parish-intake-health']) {
    if (!screens.includes(wanted)) {
      problems.push(`The admin menu does not link to ${wanted}.`);
    }
  }
  for (const screen of screens) {
    await open(`/wp-admin/admin.php?page=${screen}`);
  }
  console.log(`Opened ${screens.length} Parish Intake screens.`);

  // The same checks the wp-env job runs on MySQL, here on SQLite. Checks that queue email stay there: the mail queue
  // and the link rate limiter need MySQL's locks and LAST_INSERT_ID(), which SQLite does not have.
  for (const check of ['QueueClassificationCheck', 'MailboxTimingCheck']) {
    const failures = await php(`
      require_once ABSPATH . 'wp-admin/includes/admin.php';
      require_once '${vfsTests}/${check}.php';
      $failures = [];
      ob_start();
      try {
        ${check}::run(static function (string $message): never { throw new RuntimeException($message); });
      } catch (Throwable $failure) {
        $failures[] = $failure->getMessage() . ' (' . basename($failure->getFile()) . ':' . $failure->getLine() . ')';
      }
      ob_end_clean();
      echo json_encode($failures);`);
    problems.push(...failures);
    console.log(`${check}: ${failures.length === 0 ? 'passed' : 'failed'}.`);
  }

  const log = await php(`
    $file = WP_CONTENT_DIR . '/debug.log';
    echo json_encode(is_readable($file) ? preg_grep('/PHP Fatal|WordPress database error|SQLSTATE/', file($file)) : []);`);
  problems.push(...Object.values(log).map((line) => `Error log: ${line.slice(0, 500)}`));
} catch (error) {
  problems.push(String(error?.message ?? error));
} finally {
  await cli[Symbol.asyncDispose]();
}

if (problems.length > 0) {
  console.error(`The Playground preview is broken:\n- ${problems.join('\n- ')}`);
  process.exit(1);
}
console.log('The Playground preview works.');
process.exit(0);
