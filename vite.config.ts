import { defineConfig } from 'vite-plus';

export default defineConfig({
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            // Laravel's empty script stub: the relying party's pages load none.
            'tests/relying-party/resources/js/app.js',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            // Kept as recorded with the conformance baselines.
            'conformance/**',
            // Prose, in its own hand: tables stay unpadded.
            '**/*.md',
        ],
    },
});
