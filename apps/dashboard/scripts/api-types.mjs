// Generates src/lib/api/schema.d.ts from docs/openapi.yaml (the API contract).
//   node scripts/api-types.mjs          -> write the file   (npm run api:types)
//   node scripts/api-types.mjs --check  -> fail if it is out of date (npm run api:check, used in CI)
import { readFile, writeFile } from "node:fs/promises";
import { fileURLToPath, pathToFileURL } from "node:url";
import path from "node:path";
import openapiTS, { astToString } from "openapi-typescript";

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const specPath = path.resolve(root, "../../docs/openapi.yaml");
const outPath = path.resolve(root, "src/lib/api/schema.d.ts");

const banner =
  "/**\n * GENERATED FILE - do not edit by hand.\n * Source: docs/openapi.yaml. Regenerate with `npm run api:types`;\n * CI runs `npm run api:check` to make sure this file matches the contract.\n */\n\n";

const ast = await openapiTS(pathToFileURL(specPath), { alphabetize: true });
const generated = banner + astToString(ast);

if (process.argv.includes("--check")) {
  let current = "";
  try {
    current = await readFile(outPath, "utf8");
  } catch {
    // missing file is reported below
  }
  if (current !== generated) {
    console.error(
      "src/lib/api/schema.d.ts is out of date with docs/openapi.yaml. Run `npm run api:types` and commit the result.",
    );
    process.exit(1);
  }
  console.log("API types are up to date with docs/openapi.yaml.");
} else {
  await writeFile(outPath, generated);
  console.log(`Wrote ${path.relative(root, outPath)}`);
}
