import { randomBytes } from 'crypto';
import { readFileSync } from 'fs';
import { resolve } from 'path';

const phpunit = readFileSync(resolve(process.cwd(), 'phpunit.xml'), 'utf-8');
const declaredEnvironment = Object.fromEntries(
  [...phpunit.matchAll(/<env\s+name="([^"]+)"\s+value="([^"]*)"\s*\/>/g)]
    .map(([, name, value]) => [name, value]),
);

const required = [
  'DB_HOST',
  'DB_PORT',
  'DB_USERNAME',
  'DB_PASSWORD',
  'DB_OWNER_USERNAME',
  'DB_OWNER_PASSWORD',
  'DB_APP_USERNAME',
  'DB_APP_PASSWORD',
  'DB_CTF_AUTHORING_USERNAME',
  'DB_CTF_AUTHORING_PASSWORD',
  'DB_CTF_GRADER_USERNAME',
  'DB_CTF_GRADER_PASSWORD',
];

for (const name of required) {
  if (!declaredEnvironment[name]) {
    throw new Error(`Missing required isolated E2E credential declaration [${name}].`);
  }
}

export const isolatedE2eEnvironment = {
  ...declaredEnvironment,
  APP_ENV: 'e2e',
  APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
  DB_CONNECTION: 'pgsql',
  DB_DATABASE: 'awareness_e2e',
  DB_OWNER_DATABASE: 'awareness_e2e',
  DB_USERNAME: declaredEnvironment.DB_APP_USERNAME,
  DB_PASSWORD: declaredEnvironment.DB_APP_PASSWORD,
  DB_URL: '',
  COURSE_TEST_DATABASE: 'awareness_e2e',
  SESSION_DRIVER: 'file',
  CTF_FLAG_VERIFICATION_KEY_V1: 'ctf-e2e-verification-key-v1-only-32-bytes',
};
