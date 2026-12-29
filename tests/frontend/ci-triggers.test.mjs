import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import yaml from 'js-yaml';

for (const name of ['tests', 'lint']) {
    test(`${name} workflow starts by itself only on develop and main, otherwise by hand`, () => {
        const workflow = yaml.load(
            readFileSync(
                new URL(`../../.github/workflows/${name}.yml`, import.meta.url),
                'utf8',
            ),
        );

        assert.deepEqual(workflow.on, {
            push: { branches: ['develop', 'main'] },
            workflow_dispatch: null,
        });
    });
}
