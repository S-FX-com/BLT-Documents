/**
 * In-memory stand-in for the parts of R2Bucket the Worker uses: head, get, and
 * put with a SHA-256 integrity check and `onlyIf: If-None-Match: *`.
 */
import { createHash } from 'node:crypto';

interface Stored {
	bytes: Uint8Array;
	sha256?: string;
	contentType?: string;
}

export class FakeR2 {
	objects = new Map<string, Stored>();
	/** Runs once inside the next put(), before its condition is evaluated (to stage a race). */
	beforeCommit?: () => void;
	/** When set, every operation throws this. */
	failWith?: Error;

	seed(key: string, body: string, withChecksum = true): void {
		const bytes = new TextEncoder().encode(body);
		this.objects.set(key, { bytes, sha256: withChecksum ? sha(bytes) : undefined });
	}

	text(key: string): string | undefined {
		const stored = this.objects.get(key);
		return stored ? new TextDecoder().decode(stored.bytes) : undefined;
	}

	async head(key: string) {
		this.check();
		const stored = this.objects.get(key);
		return stored ? meta(key, stored) : null;
	}

	async get(key: string) {
		this.check();
		const stored = this.objects.get(key);
		return stored ? { ...meta(key, stored), body: new Response(stored.bytes).body } : null;
	}

	async put(
		key: string,
		value: ReadableStream,
		options: { sha256?: string; onlyIf?: Headers; httpMetadata?: { contentType?: string } } = {}
	) {
		this.check();
		const bytes = new Uint8Array(await new Response(value).arrayBuffer());
		this.beforeCommit?.();
		this.beforeCommit = undefined;
		if (options.onlyIf?.get('If-None-Match') === '*' && this.objects.has(key)) {
			return null;
		}
		if (options.sha256 && options.sha256 !== sha(bytes)) {
			throw new Error('put: The SHA-256 checksum you specified did not match what we received. (10037)');
		}
		const stored = { bytes, sha256: options.sha256, contentType: options.httpMetadata?.contentType };
		this.objects.set(key, stored);
		return meta(key, stored);
	}

	private check(): void {
		if (this.failWith) {
			throw this.failWith;
		}
	}
}

function sha(bytes: Uint8Array): string {
	return createHash('sha256').update(bytes).digest('hex');
}

function meta(key: string, stored: Stored) {
	return {
		key,
		size: stored.bytes.length,
		httpEtag: `"${sha(stored.bytes).slice(0, 32)}"`,
		checksums: { sha256: stored.sha256 ? new Uint8Array(Buffer.from(stored.sha256, 'hex')).buffer : undefined },
		writeHttpMetadata(headers: Headers) {
			if (stored.contentType) {
				headers.set('Content-Type', stored.contentType);
			}
		},
	};
}
