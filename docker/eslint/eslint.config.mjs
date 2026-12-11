import js from '@eslint/js';
import globals from 'globals';

// Each file is one function that CDP runs in a page, as a script, not as a module.
export default [
    js.configs.recommended,
    {
        files: ['**/*.js'],
        languageOptions: {
            ecmaVersion: 2024,
            sourceType: 'script',
            globals: globals.browser,
        },
    },
];
