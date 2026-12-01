/**
 * The stream half of the SSF receiver plan (openid-ssf-receiver-caep-test-plan,
 * push, static token) against the connector. Every receiver module waits for
 * the receiver to make its own stream at the suite's emulated transmitter; the
 * connector only receives (it manages no streams), so this makes the
 * stream for it, as an admin would: create with push to the connector's
 * events endpoint, read it, read its status, ask for verification, and delete
 * it once the module has gone quiet (its events delivered). The connector
 * checks each SET itself: OIDC_ISSUER is the emulated transmitter
 * (conformance/ssf/setup.sh), so its keys come from that ssf-configuration.
 *
 * Each module is a new transmitter with new keys at the same issuer, while the
 * connector refetches an issuer's keys at most once a minute (a real
 * transmitter rotates far less often), so the relying party's cache is
 * cleared before each stream: as if the rotation were a minute old.
 *
 * Usage, from the repo's root: NODE_EXTRA_CA_CERTS=<CA bundle> npx jiti
 * conformance/ssf/receiver.ts (bin/ci/conformance ssf-receiver runs it in the
 * compose environment's ssf-receiver service).
 */
import { randomUUID } from 'node:crypto';
import { setTimeout as sleep } from 'node:timers/promises';
import { artisan } from '../../tests/e2e/sso';
import { api, SUITE } from '../suite';

/** The connector's push endpoint (lanyard/connect's SecurityEventController). */
const EVENTS = 'https://lanyard-rp.test/api/ssf/events';

/** The plan's static token (conformance/ssf/plans/receiver.json). */
const TOKEN = 'lanyard-ssf-rx-token';

/** The CAEP events the connector acts on. */
const EVENTS_REQUESTED = [
    'https://schemas.openid.net/secevent/caep/event-type/session-revoked',
    'https://schemas.openid.net/secevent/caep/event-type/credential-change',
    'https://schemas.openid.net/secevent/caep/event-type/assurance-level-change',
];

/** Seconds without a new log entry after which a module's events are taken as delivered. */
const QUIET = 10;

interface Stream {
    configuration: string;
    id: string;
    logLength: number;
    quietSince: number;
}

const streams = new Map<string, Stream>();
const done = new Set<string>();

async function transmitter(
    url: string,
    method: string,
    body?: unknown,
): Promise<unknown> {
    const response = await fetch(url, {
        method,
        headers: {
            Authorization: `Bearer ${TOKEN}`,
            ...(body === undefined
                ? {}
                : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const text = await response.text();

    if (!response.ok) {
        throw new Error(`${method} ${url}: ${response.status} ${text}`);
    }

    return text === '' ? null : JSON.parse(text);
}

async function createStream(testId: string, baseUrl: string): Promise<void> {
    const base = new URL(baseUrl);
    const metadata = (await (
        await fetch(
            `${base.origin}/.well-known/ssf-configuration${base.pathname.replace(/\/$/, '')}`,
        )
    ).json()) as Record<string, string>;

    artisan('a', 'cache:clear', '--env=conformance');
    const { stream_id: id } = (await transmitter(
        metadata.configuration_endpoint,
        'POST',
        {
            delivery: { method: 'urn:ietf:rfc:8935', endpoint_url: EVENTS },
            events_requested: EVENTS_REQUESTED,
            description: 'Lanyard connector',
        },
    )) as { stream_id: string };
    const query = `?stream_id=${encodeURIComponent(id)}`;

    await transmitter(metadata.configuration_endpoint + query, 'GET');
    await transmitter(metadata.status_endpoint + query, 'GET');
    await transmitter(metadata.verification_endpoint, 'POST', {
        stream_id: id,
        state: randomUUID(),
    });
    streams.set(testId, {
        configuration: metadata.configuration_endpoint,
        id,
        logLength: 0,
        quietSince: Date.now(),
    });
    console.log(`${testId}: stream ${id} created, read and verified`);
}

async function deleteWhenQuiet(testId: string, stream: Stream): Promise<void> {
    const log = (await (await api(`log/${testId}`)).json()) as unknown[];

    if (log.length !== stream.logLength) {
        stream.logLength = log.length;
        stream.quietSince = Date.now();

        return;
    }

    if (Date.now() - stream.quietSince < QUIET * 1_000) {
        return;
    }

    streams.delete(testId);
    done.add(testId);
    await transmitter(
        `${stream.configuration}?stream_id=${encodeURIComponent(stream.id)}`,
        'DELETE',
    );
    console.log(`${testId}: stream ${stream.id} deleted`);
}

async function driveReceiverModules(running: string[]): Promise<void> {
    for (const testId of running) {
        if (done.has(testId)) {
            continue;
        }

        const stream = streams.get(testId);

        if (stream) {
            await deleteWhenQuiet(testId, stream);
            continue;
        }

        const info = (await (await api(`info/${testId}`)).json()) as {
            testName: string;
            status: string;
        };

        if (!info.testName.startsWith('openid-ssf-receiver-')) {
            done.add(testId);
            continue;
        }

        if (info.status !== 'WAITING') {
            continue;
        }

        const [{ baseUrl }] = (await (await api(`log/${testId}`)).json()) as {
            baseUrl: string;
        }[];

        await createStream(testId, baseUrl).catch((error) => {
            done.add(testId);
            console.error(`${testId}: ${String(error)}`);
        });
    }
}

console.log(`Waiting for SSF receiver tests on ${SUITE.href}`);

for (;;) {
    await (async () => {
        const running = (await (
            await api('runner/running')
        ).json()) as string[];

        await driveReceiverModules(running);
    })().catch((error) => console.error(String(error)));
    await sleep(1_000);
}
