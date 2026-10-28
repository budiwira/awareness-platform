import { execFileSync } from 'node:child_process';

export default function setup() {
  const output = execFileSync('php', ['tests/Support/seed-course-retirement-e2e.php'], {
    env: process.env,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'inherit'],
  });
  console.log(`[course-retirement-setup] ${output.trim()}`);
}
