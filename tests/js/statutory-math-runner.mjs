// Runs the website's statutory arithmetic (resources/js/statutory-math.js) for the parity test
// (tests/Feature/Website/CalculatorParityTest.php): reads {"cases": [{"fn": "ptFor", "args": [...]}, ...]} from stdin and
// prints the results as a JSON list in the same order. No network, no files.
import { annualTax, bonusFor, lwfFor, pfMonth, pfProjection, ptFor, settleCtc, taxFor } from '../../resources/js/statutory-math.js';

const fns = { ptFor, lwfFor, settleCtc, annualTax, taxFor, pfMonth, pfProjection, bonusFor };
let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => (input += chunk));
process.stdin.on('end', () => {
    const { cases } = JSON.parse(input);
    process.stdout.write(JSON.stringify(cases.map(({ fn, args }) => fns[fn](...args))));
});
