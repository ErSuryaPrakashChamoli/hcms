import { DisconnectReason, Room, RoomEvent, Track } from 'livekit-client';

/*
 * One call through our own call server (LiveKit; app/Domain/Chat/Services/CallServer.php). Loaded only when somebody enters a
 * call. Who is there, who is muted and who is speaking comes from the call server, at once, however many people there are.
 *
 * on.there(people)   { [user id]: { name, muted, speaking } } of the others
 * on.muteMe()        whoever started the call muted everyone else
 * on.lost(removed)   out of the call, and connecting again by itself did not help
 */
export const openRoom = async (media, microphone, muted, me, on) => {
    const url = media.url ?? `${location.protocol === 'https:' ? 'wss' : 'ws'}://${location.host}/media`;
    const room = new Room({ stopLocalTrackOnUnpublish: false, publishDefaults: { dtx: true, red: true } });
    const sounds = new Map();
    let closing = false;
    let due = null;

    const user = (participant) => Number(participant.identity.split(':')[0]);
    const tell = () => {
        due = null;
        const there = {};
        room.remoteParticipants.forEach((p) => { if (user(p) !== me) there[user(p)] = { name: p.name, muted: !p.isMicrophoneEnabled, speaking: p.isSpeaking }; });
        on.there(there);
    };
    // A few hundred people arriving are drawn a few times a second, not a few hundred times.
    const soon = () => { due ??= setTimeout(tell, 150); };
    [RoomEvent.ParticipantConnected, RoomEvent.ParticipantDisconnected, RoomEvent.TrackMuted, RoomEvent.TrackUnmuted, RoomEvent.TrackPublished,
        RoomEvent.TrackUnpublished, RoomEvent.ActiveSpeakersChanged, RoomEvent.Reconnected].forEach((event) => room.on(event, soon));

    room.on(RoomEvent.TrackSubscribed, (track) => { if (track.kind === Track.Kind.Audio) sounds.set(track.sid, track.attach()); });
    room.on(RoomEvent.TrackUnsubscribed, (track) => { track.detach().forEach((element) => element.remove()); sounds.delete(track.sid); });
    room.on(RoomEvent.DataReceived, (data, from, kind, topic) => {
        // Only the call server itself may ask; browsers cannot send anything but sound.
        if (from || topic !== 'mute') return;
        if (JSON.parse(new TextDecoder().decode(data)).but !== me) on.muteMe();
    });
    room.on(RoomEvent.Disconnected, (reason) => {
        if (!closing) on.lost([DisconnectReason.PARTICIPANT_REMOVED, DisconnectReason.ROOM_DELETED, DisconnectReason.DUPLICATE_IDENTITY].includes(reason));
    });

    const close = () => {
        closing = true;
        clearTimeout(due);
        sounds.forEach((element) => element.remove());
        return room.disconnect(false);
    };
    let sent;
    const mute = (yes) => (yes ? sent.mute() : sent.unmute());
    try {
        await room.connect(url, media.token);
        sent = await room.localParticipant.publishTrack(microphone, { source: Track.Source.Microphone });
        if (muted) await mute(true);
        room.startAudio().catch(() => {});
    } catch (e) {
        close();
        throw e;
    }
    tell();

    return { mute, close };
};
