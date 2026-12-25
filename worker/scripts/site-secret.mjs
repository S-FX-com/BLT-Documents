#!/usr/bin/env node
/**
 * Print the per-site secret for a site id.
 *
 *   WORKER_SECRET=... node scripts/site-secret.mjs <site-id> [epoch]
 *   node scripts/site-secret.mjs <site-id> [epoch] < master-secret-file
 *   node scripts/site-secret.mjs <site-id> [epoch]   (prompts, input hidden)
 *
 * [epoch] is the site's entry in the Worker's SITE_KEY_EPOCHS var (default 1).
 * Raise it there and here to re-key one site without touching the others.
 *
 * The master secret is never accepted as an argument (it would land in shell
 * history and the process list) and is never printed. Only the derived secret
 * goes to stdout.
 */
import { createHmac } from 'node:crypto';
import { realpathSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/** Must equal SITE_SECRET_CONTEXT in src/auth.ts. */
const SITE_SECRET_CONTEXT = 'blt-documents:site:';

/**
 * Lowercase-hex HMAC-SHA256(master, context + site), or context + "site:epoch"
 * for any epoch after the first. Must match deriveSiteSecret() in src/auth.ts.
 */
export function deriveSiteSecret(master, site, epoch = 1) {
	const message = SITE_SECRET_CONTEXT + site + (epoch > 1 ? `:${epoch}` : '');
	return createHmac('sha256', master).update(message, 'utf8').digest('hex');
}

/** Same rule the Worker enforces. */
export function isValidSite(site) {
	return typeof site === 'string' && /^[a-z0-9][a-z0-9_-]{0,63}$/.test(site);
}

/** Read one line from a terminal without echoing it. */
function promptHidden() {
	return new Promise((resolve, reject) => {
		let value = '';
		process.stderr.write('Master WORKER_SECRET (input hidden): ');
		process.stdin.setRawMode(true);
		process.stdin.setEncoding('utf8');
		const onData = (chunk) => {
			for (const char of chunk) {
				if (char === '\r' || char === '\n' || char === '\u0004') {
					process.stdin.setRawMode(false);
					process.stdin.pause();
					process.stdin.off('data', onData);
					process.stderr.write('\n');
					resolve(value);
					return;
				}
				if (char === '\u0003') {
					process.stdin.setRawMode(false);
					process.stderr.write('\n');
					reject(new Error('Cancelled.'));
					return;
				}
				value = char === '\u007f' || char === '\b' ? value.slice(0, -1) : value + char;
			}
		};
		process.stdin.on('data', onData);
	});
}

async function readMaster() {
	if (process.env.WORKER_SECRET) {
		return process.env.WORKER_SECRET.trim();
	}
	if (process.stdin.isTTY) {
		return (await promptHidden()).trim();
	}
	let input = '';
	for await (const chunk of process.stdin) {
		input += chunk;
	}
	return input.trim();
}

async function main() {
	const args = process.argv.slice(2);
	const epoch = args.length === 2 && /^[1-9]\d{0,5}$/.test(args[1]) ? Number(args[1]) : 1;
	const epochOk = args.length === 1 || (args.length === 2 && /^[1-9]\d{0,5}$/.test(args[1]));
	if (args.length < 1 || !epochOk || !isValidSite(args[0])) {
		// Deliberately does not echo the arguments: one might be a secret.
		throw new Error(
			'Usage: site-secret.mjs <site-id> [epoch]  (the Site ID from the plugin Settings screen: a-z, 0-9, "_", "-";\n' +
				'epoch is a whole number from 1, matching the site\'s entry in SITE_KEY_EPOCHS).\n' +
				'Supply the master secret in WORKER_SECRET or on stdin, never as an argument.'
		);
	}
	const master = await readMaster();
	if (!master) {
		throw new Error('No master secret. Set WORKER_SECRET or pipe it on stdin.');
	}
	process.stdout.write(`${deriveSiteSecret(master, args[0], epoch)}\n`);
}

if (process.argv[1] && realpathSync(process.argv[1]) === fileURLToPath(import.meta.url)) {
	main().catch((err) => {
		process.stderr.write(`${err.message}\n`);
		process.exit(1);
	});
}
