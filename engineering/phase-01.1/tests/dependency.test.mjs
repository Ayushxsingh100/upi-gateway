import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const lab = join(root, '.local-snapshot', 'phase-01', 'worktree');
const json = file => JSON.parse(readFileSync(file, 'utf8'));
const hash = file => createHash('sha256').update(readFileSync(file)).digest('hex');

test('DEP-01 the lab uses the audited PHP and npm lockfiles and installed package versions', () => {
  for (const lockfile of ['composer.lock', 'package-lock.json']) {
    assert.equal(hash(join(root, lockfile)), hash(join(lab, lockfile)), lockfile);
  }
  const composer = json(join(root, 'composer.lock'));
  const packages = json(join(lab, 'vendor', 'composer', 'installed.json')).packages;
  const locked = new Map([...composer.packages, ...composer['packages-dev']].map(item => [item.name, item]));
  assert.equal(packages.length, locked.size);
  for (const actual of packages) {
    const expected = locked.get(actual.name);
    assert.ok(expected, actual.name);
    assert.equal(actual.version, expected.version, actual.name);
    assert.equal(actual.dist?.reference, expected.dist?.reference, actual.name);
    assert.equal(actual.source?.reference, expected.source?.reference, actual.name);
  }
  const phpPackage = json(join(root, 'composer.json'));
  const lock = json(join(root, 'package-lock.json'));
  for (const [key, expected] of Object.entries(lock.packages)) {
    if (!key) continue;
    const file = join(lab, key, 'package.json');
    if (!existsSync(file)) {
      assert.ok(expected.optional, key+' is not installed');
      continue;
    }
    assert.equal(json(file).version, expected.version, key);
    const source = expected.inBundle ? lock.packages[key.slice(0, key.lastIndexOf('/node_modules/'))] : expected;
    assert.match(source?.resolved ?? '', /^https:\/\/registry\.npmjs\.org\//, key);
    assert.match(source?.integrity ?? '', /^sha(1|512)-/, key);
  }
  const directPackages = Object.keys({ ...phpPackage.require, ...lock.packages[''].devDependencies });
  assert.ok(!directPackages.some(name => /razorpay|cashfree/i.test(name)));
  const publicBuild = join(lab, 'public', 'build');
  const manifest = json(join(publicBuild, 'manifest.json'));
  for (const entry of Object.values(manifest)) {
    assert.match(entry.file, /^assets\/[a-zA-Z0-9._-]+$/);
    assert.ok(existsSync(join(publicBuild, entry.file)), entry.file);
  }
});
