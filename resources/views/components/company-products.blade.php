@props(['services'])
        <section id="layanan" class="scroll-mt-6 rounded-3xl px-3 py-8 sm:p-9">
            <h2 class="text-center text-2xl font-bold tracking-tight sm:text-3xl">Produk dan layanan</h2>
            <div class="mt-7 grid auto-rows-fr grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($services as $key => [$name, $description, $url])
                    <article @class(['relative flex flex-col items-center rounded-2xl border border-indigo-100 px-2 py-5 text-center', 'portal-service bg-white' => $url, 'bg-white/50' => !$url])>
                        <x-category-icon :type="$key" />
                        <h3 class="mt-3 font-bold">
                            @if ($url)
                                <a href="{{ $url }}" class="after:absolute after:inset-0 after:rounded-2xl hover:text-indigo-700">{{ $name }}</a>
                            @else
                                {{ $name }}
                            @endif
                        </h3>
                        <p class="mt-1 w-full break-words text-sm text-slate-600">{{ $description }}</p>
                    </article>
                @endforeach
            </div>
        </section>
