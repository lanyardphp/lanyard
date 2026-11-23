/**
 * What both bridges (conformance/bridge.ts for the provider plans,
 * conformance/rp/bridge.ts for the relying-party plans) need from the OpenID
 * conformance suite: its API, the state of a test, and a browser that only
 * trusts certificates Node verified.
 */
import { createHash, X509Certificate } from 'node:crypto';
import { connect } from 'node:tls';
import { chromium, type Browser } from '@playwright/test';

export const SUITE = new URL(
    process.env.CONFORMANCE_SERVER ?? 'https://localhost.emobix.co.uk:8443/',
);

export async function api(path: string, init?: RequestInit): Promise<Response> {
    const response = await fetch(new URL(`api/${path}`, SUITE), init);

    if (!response.ok && response.status !== 404) {
        throw new Error(`${init?.method ?? 'GET'} ${path}: ${response.status}`);
    }

    return response;
}

export interface TestInfo {
    testName: string;
    status: string;
    summary?: string;
}

export async function testInfo(testId: string): Promise<TestInfo> {
    return (await (await api(`info/${testId}`)).json()) as TestInfo;
}

export function hasEnded({ status }: TestInfo): boolean {
    return status === 'FINISHED' || status === 'INTERRUPTED';
}

/**
 * A host's certificate key, once Node has verified the certificate against
 * its CAs (NODE_EXTRA_CA_CERTS). Chromium is told to accept exactly that key:
 * on macOS it only takes CAs from the keychain, and in the Playwright
 * container it doesn't know the compose environment's CA.
 */
function verifiedKey(url: URL): Promise<string> {
    return new Promise((resolve, reject) => {
        const socket = connect(
            {
                host: url.hostname,
                port: Number(url.port || 443),
                servername: url.hostname,
            },
            () => {
                const { publicKey } = new X509Certificate(
                    socket.getPeerCertificate().raw,
                );
                socket.end();
                resolve(
                    createHash('sha256')
                        .update(
                            publicKey.export({ type: 'spki', format: 'der' }),
                        )
                        .digest('base64'),
                );
            },
        );
        socket.on('error', reject);
    });
}

/** Chromium accepting the certificates of these hosts, and no others it doesn't already trust. */
export async function browserTrusting(hosts: URL[]): Promise<Browser> {
    const keys = new Set(await Promise.all(hosts.map(verifiedKey)));

    return chromium.launch({
        args: [`--ignore-certificate-errors-spki-list=${[...keys].join(',')}`],
    });
}
