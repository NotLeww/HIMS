@props(['sticky' => true])

<thead {{ $attributes->merge([
    'class' => 'bg-neutral-50 dark:bg-neutral-800 '.($sticky ? 'sticky top-0 z-10' : ''),
]) }}>
    <tr class="border-b border-neutral-200 dark:border-neutral-700">
        {{ $slot }}
    </tr>
</thead>
