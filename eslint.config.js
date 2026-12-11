import js from '@eslint/js';
import stylistic from '@stylistic/eslint-plugin';
import prettier from 'eslint-config-prettier/flat';
import importPlugin from 'eslint-plugin-import';
import react from 'eslint-plugin-react';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import typescript from 'typescript-eslint';

const controlStatements = [
    'if',
    'return',
    'for',
    'while',
    'do',
    'switch',
    'try',
    'throw',
];
const paddingAroundControl = [
    ...controlStatements.flatMap((stmt) => [
        { blankLine: 'always', prev: '*', next: stmt },
        { blankLine: 'always', prev: stmt, next: '*' },
    ]),
];

/** @type {import('eslint').Linter.Config[]} */
export default [
    js.configs.recommended,
    reactHooks.configs.flat['recommended-latest'],
    ...typescript.configs.recommended,
    {
        ...react.configs.flat.recommended,
        ...react.configs.flat['jsx-runtime'],
        languageOptions: {
            globals: {
                ...globals.browser,
            },
        },
        rules: {
            'react/react-in-jsx-scope': 'off',
            'react/prop-types': 'off',
            'react/no-unescaped-entities': 'off',
        },
        settings: {
            react: {
                version: 'detect',
            },
        },
    },
    {
        plugins: {
            import: importPlugin,
        },
        settings: {
            'import/resolver': {
                typescript: {
                    alwaysTryTypes: true,
                    project: './tsconfig.json',
                },
                node: true,
            },
        },
        rules: {
            '@typescript-eslint/no-explicit-any': 'off',
            '@typescript-eslint/consistent-type-imports': [
                'error',
                {
                    prefer: 'type-imports',
                    fixStyle: 'separate-type-imports',
                },
            ],
            'import/order': [
                'error',
                {
                    groups: [
                        'builtin',
                        'external',
                        'internal',
                        'parent',
                        'sibling',
                        'index',
                    ],
                    alphabetize: { order: 'asc', caseInsensitive: true },
                },
            ],
            'import/consistent-type-specifier-style': [
                'error',
                'prefer-top-level',
            ],
        },
    },
    {
        plugins: {
            '@stylistic': stylistic,
        },
        rules: {
            '@stylistic/brace-style': ['error', '1tbs', { allowSingleLine: false }],
            '@stylistic/padding-line-between-statements': [
                'error',
                ...paddingAroundControl,
            ],
        },
    },
    {
        // O <Head> do Inertia, no SSR, escapa os atributos e o `title`, mas
        // escreve o texto dos filhos tal e qual no HTML: um
        // <Head><title>{nome}</title></Head> com um nome vindo de um cliente
        // ("</title><script>...") era HTML injetado na pagina servida
        // (revisao de seguranca de 2026-12-10). O titulo vai sempre no
        // `title` do <Head>; dados nunca entram como texto de um filho.
        rules: {
            'no-restricted-syntax': [
                'error',
                {
                    selector:
                        "JSXElement[openingElement.name.name='Head'] JSXElement[openingElement.name.name=/^(title|script|style|noscript)$/] JSXExpressionContainer",
                    message:
                        'No <Head>, o texto dos filhos sai sem escape no SSR: usa <Head title={...}> ou um atributo (ex.: <meta content={...}>).',
                },
                {
                    selector:
                        "JSXElement[openingElement.name.name='Head'] JSXAttribute[name.name='dangerouslySetInnerHTML']",
                    message:
                        'No <Head>, o dangerouslySetInnerHTML sai tal e qual no SSR.',
                },
            ],
        },
    },
    {
        ignores: [
            // Pastas de trabalho das sessoes (git worktrees em
            // .claude/worktrees): cada uma traz o seu vendor/ e o seu
            // public/build, e os padroes abaixo so apanham os da raiz. Sem
            // isto o `eslint .` dava dezenas de milhares de erros em codigo
            // de terceiros — e o `npm run lint`, que leva --fix, reescrevia-o.
            '.claude',
            '.omc',
            '.superpowers',
            // Ferramentas locais de documentacao (o gerador das paginas
            // legais), que nunca chegam a app: o lint delas parava o Jenkins.
            'docs',
            'vendor',
            'node_modules',
            'public',
            'bootstrap/ssr',
            'tailwind.config.js',
            'vite.config.ts',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
    },
    prettier,
    {
        plugins: {
            '@stylistic': stylistic,
        },
        rules: {
            curly: ['error', 'all'],
            '@stylistic/brace-style': ['error', '1tbs', { allowSingleLine: false }],
        },
    },
];
