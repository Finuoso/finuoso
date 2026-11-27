/**
 * The third side of the client API's contract (docs/api/README.md).
 *
 * ApiContractTest (PHP) holds the server to `docs/api/fixtures/` by shape;
 * this holds the fixtures to `docs/api/openapi.yaml` by schema. Between them
 * the server, the fixtures an app is built against and the spec describing
 * them cannot drift apart without one of the two suites failing.
 *
 * Each fixture names the request that produced it; that picks the operation
 * and the status picks the response schema. The spec's object schemas are
 * closed for this check only (`additionalProperties: false` where the spec
 * says nothing), so a field the server sends but the spec does not describe
 * fails here — the published spec leaves them open, since a client must
 * tolerate fields it does not know.
 */
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import Ajv2020 from 'ajv/dist/2020.js';
import { parse } from 'yaml';
import { describe, expect, it } from 'vitest';

const root = join(__dirname, '../../docs/api');
const spec = parse(readFileSync(join(root, 'openapi.yaml'), 'utf8'));
const fixtures = readdirSync(join(root, 'fixtures')).filter((file) => file.endsWith('.json'));

/** Point every local `#/…` reference at the schema registered below, and close every object. */
function prepare(node) {
    if (Array.isArray(node)) return node.map(prepare);
    if (node === null || typeof node !== 'object') return node;

    const copy = Object.fromEntries(Object.entries(node).map(([key, value]) => [
        key,
        key === '$ref' ? value.replace(/^#\//, 'openapi#/') : prepare(value),
    ]));

    if (copy.properties && copy.additionalProperties === undefined) copy.additionalProperties = false;

    return copy;
}

const ajv = new Ajv2020({ strict: false, validateFormats: false, allErrors: true });
// Only the schemas: the rest of an OpenAPI document is not JSON Schema.
ajv.addSchema({ $id: 'openapi', components: { schemas: prepare(spec.components.schemas) } });

/** The spec operation a fixture's request reached, matching path templates segment by segment. */
function operationFor(method, path) {
    const segments = path.replace(/^\/api\/v1/, '').split('?')[0].split('/');

    for (const [template, item] of Object.entries(spec.paths)) {
        const parts = template.split('/');
        const matches = parts.length === segments.length
            && parts.every((part, i) => part.startsWith('{') || part === segments[i]);

        if (matches && item[method.toLowerCase()]) return item[method.toLowerCase()];
    }

    return null;
}

function responseFor(operation, status) {
    let response = operation.responses[String(status)];
    if (response?.$ref) response = spec.components.responses[response.$ref.split('/').pop()];

    return response?.content?.['application/json']?.schema ?? null;
}

describe('docs/api fixtures', () => {
    it('cover something', () => {
        expect(fixtures.length).toBeGreaterThan(20);
    });

    it.each(fixtures)('%s matches openapi.yaml', (file) => {
        const fixture = JSON.parse(readFileSync(join(root, 'fixtures', file), 'utf8'));
        const operation = operationFor(fixture.request.method, fixture.request.path);
        expect(operation, `no operation for ${fixture.request.method} ${fixture.request.path}`).not.toBeNull();

        const schema = responseFor(operation, fixture.status);
        expect(schema, `${operation.operationId} documents no ${fixture.status}`).not.toBeNull();

        const validate = ajv.compile(prepare(schema));
        const valid = validate(fixture.body);
        expect(valid, JSON.stringify(validate.errors, null, 2)).toBe(true);
    });
});
