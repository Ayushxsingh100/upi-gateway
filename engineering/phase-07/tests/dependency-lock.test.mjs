import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const candidateRoot = resolve(process.env.UPI_CANDIDATE_ROOT || fileURLToPath(new URL('../../../', import.meta.url)));
const readJson = file => JSON.parse(readFileSync(file, 'utf8'));

test('DEP-01-CANDIDATE locked PHP, frontend manifest, and npm constraints match candidate', () => {
  assert.ok(existsSync(join(candidateRoot, 'composer.lock')), 'composer.lock missing');
  assert.ok(existsSync(join(candidateRoot, 'package-lock.json')), 'package-lock.json missing');

  const composerLock = readJson(join(candidateRoot, 'composer.lock'));
  const installed = readJson(join(candidateRoot, 'vendor', 'composer', 'installed.json')).packages;
  const locked = new Map([...composerLock.packages, ...composerLock['packages-dev']].map(item => [item.name, item]));
  assert.equal(installed.length, locked.size, 'installed Composer packages differ from composer.lock');
  for (const actual of installed) {
    const expected = locked.get(actual.name);
    assert.ok(expected, actual.name);
    assert.equal(actual.version, expected.version, actual.name);
    assert.equal(actual.dist?.reference, expected.dist?.reference, actual.name);
    assert.equal(actual.source?.reference, expected.source?.reference, actual.name);
  }

  const phpPkg = readJson(join(candidateRoot, 'composer.json'));
  const npmLock = readJson(join(candidateRoot, 'package-lock.json'));
  const directPackages = Object.keys({ ...phpPkg.require, ...npmLock.packages[''].devDependencies });
  assert.ok(!directPackages.some(name => /razorpay|cashfree/i.test(name)), 'forbidden commercial gateway dependency present');

  const nodeModulesDir = join(candidateRoot, 'node_modules');
  if (existsSync(nodeModulesDir)) {
    for (const [key, expected] of Object.entries(npmLock.packages)) {
      if (!key) continue;
      const pkgJson = join(candidateRoot, key, 'package.json');
      if (!existsSync(pkgJson)) {
        assert.ok(expected.optional, key + ' is missing from node_modules');
        continue;
      }
      assert.equal(readJson(pkgJson).version, expected.version, key);
      const source = expected.inBundle ? npmLock.packages[key.slice(0, key.lastIndexOf('/node_modules/'))] : expected;
      assert.match(source?.resolved ?? '', /^https:\/\/registry\.npmjs\.org\//, key);
      assert.match(source?.integrity ?? '', /^sha(1|512)-/, key);
    }
  }

  const publicBuild = join(candidateRoot, 'public', 'build');
  const manifest = readJson(join(publicBuild, 'manifest.json'));
  for (const entry of Object.values(manifest)) {
    assert.match(entry.file, /^assets\/[a-zA-Z0-9._-]+$/);
    assert.ok(existsSync(join(publicBuild, entry.file)), entry.file);
  }
});
