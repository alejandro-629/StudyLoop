/**
 * Alpine state for the AI draft workbench's presence channel
 * (`presence-course.{id}.drafts`, authorized by routes/channels.php).
 *
 * - run updates reload the Livewire component;
 * - a decided draft is reported to the component, which tells the
 *   reviewer if it was the one they had open;
 * - reviewers whisper which draft they have open, so the page can warn
 *   when two people look at the same one. Whispers come from other
 *   course staff and are only a hint: decisions are still locked and
 *   checked on the server.
 */
export function draftLive({ channel, me }) {
  return {
    live: false,
    reviewers: [],
    presence: null,

    init() {
      if (!window.Echo) {
        return;
      }

      this.presence = window.Echo.join(channel)
        .here((members) => {
          this.reviewers = members.filter((member) => member.id !== me).map((member) => ({ ...member, draft: null }));
          this.live = true;
          this.announce();
        })
        .joining((member) => {
          if (member.id === me) return;
          this.reviewers = [...this.reviewers.filter((reviewer) => reviewer.id !== member.id), { ...member, draft: null }];
          this.announce();
        })
        .leaving((member) => {
          this.reviewers = this.reviewers.filter((reviewer) => reviewer.id !== member.id);
        })
        .listenForWhisper('viewing', (event) => {
          const reviewer = this.reviewers.find((candidate) => candidate.id === event.id);
          if (reviewer) reviewer.draft = Number.isInteger(event.draft) ? event.draft : null;
        })
        .listen('.draft.run-updated', () => this.$wire.$refresh())
        .listen('.draft.decided', (event) => this.$wire.draftDecided(event.draftId))
        .error(() => {
          this.live = false;
        });

      this.$wire.$watch('selectedId', () => this.announce());
    },

    destroy() {
      window.Echo?.leave(channel);
    },

    announce() {
      this.presence?.whisper('viewing', { id: me, draft: this.$wire.selectedId });
    },

    viewing(draftId) {
      return this.reviewers.filter((reviewer) => reviewer.draft === draftId);
    },
  };
}
