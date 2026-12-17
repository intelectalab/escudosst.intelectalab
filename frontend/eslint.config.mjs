import { dirname } from "path";
import { fileURLToPath } from "url";
import { FlatCompat } from "@eslint/eslintrc";

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);

const compat = new FlatCompat({
  baseDirectory: __dirname,
});

const eslintConfig = [
  ...compat.extends("next/core-web-vitals", "next/typescript"),
  {
    // Un JSX suelto es casi siempre un «return» cortado por un salto de línea (pasó con el reembolso del pedido el 3/12):
    // «if (...) return\n <X />;» devuelve nada y el componente no aparece.
    rules: {
      "@typescript-eslint/no-unused-expressions": ["error", { enforceForJSX: true, allowShortCircuit: true, allowTernary: true, allowTaggedTemplates: true }],
    },
  },
  {
    // Pruebas de Playwright: sus fixtures llaman a «use», que no es el hook de React.
    files: ["e2e/**/*.ts"],
    rules: { "react-hooks/rules-of-hooks": "off" },
  },
  {
    ignores: [
      "e2e/_video/**",
      "e2e-report/**",
      "test-results/**",
      "node_modules/**",
      ".next/**",
      "out/**",
      "build/**",
      "next-env.d.ts",
    ],
  },
];

export default eslintConfig;
