import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: 'class',
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './resources/views/**/*.blade.php',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['Inter', ...defaultTheme.fontFamily.sans],
            },
            colors: {
                // Official DITCS HIMS Botanical Green primary scale
                // Light primary: #15803D (600), secondary: #166534 (700), soft accent: #EAF7EF (50)
                // Dark primary: #71D692 (400), secondary: #178448 (500), soft accent: #243C2E (900)
                primary: {
                    50: '#eaf7ef',
                    100: '#dcf3e3',
                    200: '#cbe9d4',
                    300: '#91e3a9',
                    400: '#71d692',
                    500: '#178448',
                    600: '#15803d',
                    700: '#166534',
                    800: '#14532d',
                    900: '#243c2e',
                    950: '#1a3024',
                },
                // Semantic status colors harmonized with HIMS-UI-TEMPLATE.html
                success: {
                    50: '#eaf7ef',
                    100: '#dcf3e3',
                    200: '#cbe9d4',
                    300: '#96e6ad',
                    400: '#71d692',
                    500: '#178448',
                    600: '#15803d',
                    700: '#166534',
                    800: '#274834',
                    900: '#243c2e',
                    950: '#1a3024',
                },
                warning: {
                    50: '#fff4dc',
                    100: '#fef3c7',
                    200: '#fde68a',
                    300: '#f4d58a',
                    400: '#f5c77f',
                    500: '#b97321',
                    600: '#9a6c16',
                    700: '#9a6c16',
                    800: '#78350f',
                    900: '#4d4125',
                    950: '#352c17',
                },
                danger: {
                    50: '#ffebe8',
                    100: '#fee2e2',
                    200: '#fecaca',
                    300: '#f1aaa4',
                    400: '#f1aaa4',
                    500: '#dc644e',
                    600: '#bc5149',
                    700: '#a33a33',
                    800: '#7f1d1d',
                    900: '#4e3231',
                    950: '#382120',
                },
                // Botanical neutral scale aligned with official light & dark surfaces, borders, and ink
                neutral: {
                    50: '#f7faf8',
                    100: '#e6f3e9',
                    200: '#dbe8de',
                    300: '#c4d8ca',
                    400: '#a6baad',
                    500: '#748579',
                    600: '#557263',
                    700: '#34483b',
                    800: '#1a3024',
                    900: '#1c2d23',
                    950: '#101b17',
                },
            },
            spacing: {
                '18': '4.5rem',
                '88': '22rem',
                '112': '28rem',
                '128': '32rem',
            },
            borderRadius: {
                'sm': '0.25rem',
                DEFAULT: '0.375rem',
                'md': '0.5rem',
                'lg': '0.75rem',
                'xl': '1rem',
            },
            boxShadow: {
                'sm': '0 1px 2px 0 rgb(0 0 0 / 0.05)',
                DEFAULT: '0 1px 3px 0 rgb(0 0 0 / 0.1), 0 1px 2px -1px rgb(0 0 0 / 0.1)',
                'md': '0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1)',
                'lg': '0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1)',
            },
            // Motion for the public pages (landing + sign in). Entrance
            // animations use `backwards` fill mode so a staggered
            // [animation-delay:...] holds the "from" state instead of
            // flashing unstyled content, and so hover transforms still work
            // once the animation has finished. app.css disables all of these
            // under prefers-reduced-motion.
            keyframes: {
                'fade-up': {
                    from: { opacity: '0', transform: 'translateY(1.5rem)' },
                    to: { opacity: '1', transform: 'translateY(0)' },
                },
                'fade-in': {
                    from: { opacity: '0' },
                    to: { opacity: '1' },
                },
                'fade-in-scale': {
                    from: { opacity: '0', transform: 'translateY(1rem) scale(0.98)' },
                    to: { opacity: '1', transform: 'translateY(0) scale(1)' },
                },
                'slow-zoom': {
                    from: { transform: 'scale(1)' },
                    to: { transform: 'scale(1.08)' },
                },
                'float-slow': {
                    '0%, 100%': { transform: 'translate3d(0, 0, 0) scale(1)' },
                    '50%': { transform: 'translate3d(1.5rem, -2rem, 0) scale(1.12)' },
                },
                'drift-slow': {
                    '0%, 100%': { transform: 'translate3d(0, 0, 0) scale(1)' },
                    '50%': { transform: 'translate3d(-2rem, 1.5rem, 0) scale(1.08)' },
                },
                'ping-dot': {
                    '0%': { boxShadow: '0 0 0 0 rgb(21 128 61 / 0.45)' },
                    '70%': { boxShadow: '0 0 0 0.5rem rgb(21 128 61 / 0)' },
                    '100%': { boxShadow: '0 0 0 0 rgb(21 128 61 / 0)' },
                },
                'sheen': {
                    from: { transform: 'translateX(-100%)' },
                    to: { transform: 'translateX(100%)' },
                },
            },
            animation: {
                'fade-up': 'fade-up 0.75s cubic-bezier(0.16, 1, 0.3, 1) backwards',
                'fade-in': 'fade-in 0.9s ease-out backwards',
                'fade-in-scale': 'fade-in-scale 0.8s cubic-bezier(0.16, 1, 0.3, 1) backwards',
                'slow-zoom': 'slow-zoom 28s ease-in-out infinite alternate',
                'float-slow': 'float-slow 16s ease-in-out infinite',
                'drift-slow': 'drift-slow 22s ease-in-out infinite',
                'ping-dot': 'ping-dot 2.8s cubic-bezier(0.4, 0, 0.6, 1) infinite',
                'sheen': 'sheen 7s ease-in-out infinite',
            },
        },
    },

    plugins: [forms],
};
