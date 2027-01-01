// Mock `laravel-react-i18n` untuk tes: menerjemahkan dari lang/id yang asli, supaya harapan tes tetap teks Indonesia.
// Pakai: vi.mock("laravel-react-i18n", () => import("@/test-i18n-id"));
// shortcut: hanya membaca array PHP satu baris per kunci dengan string kutip tunggal; kunci lain dikembalikan apa adanya.
import { readFileSync } from "node:fs";
import path from "node:path";

const FILES = [
  "core/common",
  "core/dashboard",
  "core/form",
  "core/formtable",
  "core/toast",
  "core/printTemplate",
  "report",
];
const messages = {};

for (const file of FILES) {
  const source = readFileSync(
    path.resolve(process.cwd(), `lang/id/${file}.php`),
    "utf8",
  );
  const stack = [file.replaceAll("/", ".")];
  for (const line of source.split("\n")) {
    const match = line.match(/^\s*'([^']+)'\s*=>\s*(\[|'((?:\\.|[^'\\])*)'),/);
    const open = line.match(/^\s*'([^']+)'\s*=>\s*\[\s*$/);
    if (open) {
      stack.push(open[1]);
    } else if (match) {
      messages[[...stack, match[1]].join(".")] = match[3].replace(
        /\\(.)/g,
        "$1",
      );
    } else if (/^\s*\],/.test(line)) {
      stack.pop();
    }
  }
}

const api = {
  t: (key, params = {}) =>
    Object.entries(params).reduce(
      (text, [name, value]) => text.replaceAll(`:${name}`, value),
      messages[key] ?? key,
    ),
  currentLocale: () => "id",
};

export const useLaravelReactI18n = () => api;
