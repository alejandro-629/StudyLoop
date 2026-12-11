// Alpine ships with Livewire 3 and is started by @livewireScripts.
import './echo';
import { draftLive } from './draft-live';

document.addEventListener('alpine:init', () => {
  window.Alpine.data('draftLive', draftLive);
});
