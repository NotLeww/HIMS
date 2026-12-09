<button {{ $attributes->merge(['type' => 'button', 'class' => 'inline-flex items-center px-4 py-2 bg-white border border-neutral-200 rounded-md font-semibold text-xs text-neutral-900 uppercase tracking-widest shadow-sm hover:bg-primary-50 hover:text-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-600 focus:ring-offset-2 disabled:opacity-25 transition ease-in-out duration-150 dark:bg-neutral-900 dark:border-neutral-700 dark:text-neutral-100 dark:hover:bg-primary-900 dark:focus:ring-primary-400 dark:focus:ring-offset-neutral-900']) }}>
    {{ $slot }}
</button>
