<x-signed-card title="A" user_id="1"><x-slot:footer>B</x-slot></x-signed-card>
<x-signed-card :title="1" :size="null" user_id="1"><x-slot:footer>B</x-slot></x-signed-card>
<x-signed-card :title="'A'" :size="2" user_id="1"></x-signed-card>
<x-signed-card user_id="1"><x-slot:footer>B</x-slot></x-signed-card>
<x-signed-card title="A" user_id="1"><x-signed-card title="A" user_id="1"><x-slot:footer>B</x-slot></x-signed-card></x-signed-card>
<x-signed-card {{ $attributes }} />
