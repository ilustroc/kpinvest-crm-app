<span
    {{ $attributes->merge([
        'class' => 'inline-flex items-center gap-1.5 rounded-full bg-kp-primary-soft px-2.5 py-1 text-[10.5px] font-semibold text-kp-secondary-dark',
    ]) }}
    role="status"
    aria-label="En espera de aprobación del administrador"
    title="En espera de aprobación del administrador"
>
    <span
        class="size-3 shrink-0 rounded-full border-2 border-kp-secondary-border border-t-kp-secondary-dark motion-safe:animate-spin motion-reduce:animate-none"
        aria-hidden="true"
    ></span>
    <span>En espera</span>
</span>
