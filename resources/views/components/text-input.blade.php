@props(['disabled' => false])

<input @disabled($disabled) {{ $attributes->merge(['class' => 'border-neutral-200 focus:border-primary-600 focus:ring-primary-600/20 rounded-md shadow-sm dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100 dark:placeholder:text-neutral-400 dark:focus:border-primary-400 dark:focus:ring-primary-400/25']) }}>
