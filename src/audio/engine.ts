// Playback engines for PlayerScreen. Same interface, two implementations:
//  • demo (API.mock): a clock that advances the position — no audio files in the demo build
//  • live: expo-audio playlist, one track per chapter, streamed from the backend's signed URLs
//    (GET /api/v1/audio/{book}); background playback + lock-screen controls.
// The screen keeps everything around it (chapters UI, sleep timer, bookmarks, saved position).
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { AudioPlaylist, setAudioModeAsync, useAudioPlaylist, useAudioPlaylistStatus } from 'expo-audio';
import { api, API, ApiError, AudioPlaylistData } from '../api';
import { offlineBook, offlinePlaylist } from './offline';

export type EngineChapter = { n: number; title: string; sec: number; start: number };

export type EngineArgs = {
  bookId: string;
  title: string;
  artist: string;
  artwork?: string;
  /** chapters of the book (for the demo clock and the chapter-end stop) */
  chapters: EngineChapter[];
  /** where playback may run to: the whole book, or the free sample */
  limit: number;
  startPos: number;
  /** pause when a chapter ends instead of continuing (auto-next off / sleep «end of chapter») */
  stopAtChapterEnd: boolean;
  /** called when playback paused itself at a chapter end */
  onChapterStop: () => void;
  /** live: a downloaded copy may be played without a connection (its offline period hasn't ended) */
  offlineAllowed?: boolean;
};

export type Engine = {
  pos: number;
  playing: boolean;
  setPlaying: (on: boolean) => void;
  seek: (sec: number) => void;
  speed: number;
  setSpeed: (x: number) => void;
  /** live: the playlist is still loading */
  loading: boolean;
  error: string | null;
  /** live: length of the server's free sample (non-owners) */
  sampleSec: number | null;
  retry: () => void;
};

/* ---------------- demo: simulated clock ---------------- */
function useClockEngine({ chapters, limit, startPos, stopAtChapterEnd, onChapterStop }: EngineArgs): Engine {
  const [pos, setPos] = useState(startPos);
  const [playing, setPlaying] = useState(true);
  const [speed, setSpeed] = useState(1);
  const posRef = useRef(pos);
  const stopCb = useRef(onChapterStop);
  useEffect(() => { stopCb.current = onChapterStop; });

  useEffect(() => {
    if (!playing || !limit) return;
    const t = setInterval(() => {
      const p = posRef.current;
      let n = Math.min(limit, p + speed);
      let stop = n >= limit;
      const c = chapters.find((x) => p < x.start + x.sec);
      if (c && n >= c.start + c.sec && stopAtChapterEnd) { n = c.start + c.sec; stop = true; stopCb.current(); }
      posRef.current = n;
      setPos(n);
      if (stop) setPlaying(false);
    }, 1000);
    return () => clearInterval(t);
  }, [playing, speed, limit, chapters, stopAtChapterEnd]);

  const seek = useCallback((sec: number) => { const v = Math.max(0, Math.min(limit, sec)); posRef.current = v; setPos(v); }, [limit]);
  return { pos, playing, setPlaying, seek, speed, setSpeed, loading: false, error: null, sampleSec: null, retry: () => {} };
}

/* ---------------- live: expo-audio playlist ---------------- */
const setRate = (p: AudioPlaylist, x: number) => { p.playbackRate = x; };
const startsOf = (d: AudioPlaylistData) => d.chapters.reduce<number[]>((acc, c, i) => [...acc, i ? acc[i - 1] + d.chapters[i - 1].sec : 0], []);
function locateIn(starts: number[], sec: number) {
  let i = 0;
  while (i + 1 < starts.length && sec >= starts[i + 1]) i++;
  return { index: i, off: Math.max(0, sec - (starts[i] ?? 0)) };
}

function useServerEngine({ bookId, title, artist, artwork, startPos, stopAtChapterEnd, onChapterStop, offlineAllowed }: EngineArgs): Engine {
  const playlist = useAudioPlaylist({ updateInterval: 500 });
  const status = useAudioPlaylistStatus(playlist);
  const [data, setData] = useState<AudioPlaylistData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  const [speed, setSpeedState] = useState(1);
  const [wantPlay, setWantPlay] = useState(true);
  // a seek waiting for its track to load; while set, the UI shows heldPos
  const pending = useRef<{ index: number; off: number } | null>(null);
  const [seeking, setSeeking] = useState(true);
  const [heldPos, setHeldPos] = useState(startPos);
  const lastPos = useRef(startPos);
  const stopCb = useRef(onChapterStop);
  const stopAtEnd = useRef(stopAtChapterEnd);
  const offlineOk = useRef(!!offlineAllowed);
  useEffect(() => { stopCb.current = onChapterStop; stopAtEnd.current = stopAtChapterEnd; offlineOk.current = !!offlineAllowed; });

  // starts of the server's tracks on the book's timeline
  const starts = useMemo(() => (data ? startsOf(data) : []), [data]);

  // 1) background-capable audio session, once
  useEffect(() => {
    setAudioModeAsync({ playsInSilentMode: true, shouldPlayInBackground: true, interruptionMode: 'doNotMix' }).catch(() => {});
  }, []);

  // 2) signed chapter URLs from the server (again when they expire or on retry)
  useEffect(() => {
    let on = true;
    const use = (d: AudioPlaylistData) => {
      // resume where the listener was (a sample never goes past its end)
      const at = d.owned ? lastPos.current : Math.min(lastPos.current, d.sampleSec ?? 0);
      pending.current = locateIn(startsOf(d), at);
      setHeldPos(at);
      setSeeking(true);
      setError(null);
      setData(d);
    };
    api.audio(bookId)
      .then((d) => {
        if (!on) return;
        // the server confirmed ownership: play the downloaded files where we have them (no data use)
        const local = d.owned ? offlineBook(bookId) : null;
        use(local ? { ...d, chapters: d.chapters.map((c) => ({ ...c, url: local.chapters.find((x) => x.n === c.n)?.uri ?? c.url })) } : d);
      })
      .catch((e) => {
        if (!on) return;
        // no connection (or server down): a still-valid downloaded copy plays offline
        const local = offlineOk.current && !(e instanceof ApiError && e.status >= 400 && e.status < 500) ? offlineBook(bookId) : null;
        if (local) use(offlinePlaylist(local));
        else setError(e instanceof ApiError ? e.message : 'دریافت فایل صوتی ممکن نشد.');
      });
    return () => { on = false; };
  }, [bookId, attempt]);

  // 3) load the tracks, then jump to the saved position
  useEffect(() => {
    if (!data?.chapters.length) return;
    playlist.clear();
    data.chapters.forEach((c) => playlist.add({ uri: c.url }));
    const target = pending.current;
    if (target && target.index > 0) playlist.skipTo(target.index);
  }, [data, playlist]);

  // 4) apply a pending seek once its track is current and loaded. The web playlist never reports a
  //    preloaded next track as loaded, so fall back to seeking after a moment (media elements accept it).
  useEffect(() => {
    const p = pending.current;
    if (!p || status.currentIndex !== p.index) return;
    const apply = () => {
      if (pending.current !== p) return;
      pending.current = null;
      playlist.seekTo(p.off).catch(() => {}).finally(() => {
        setSeeking(false);
        if (wantPlay) playlist.play();
      });
    };
    if (status.isLoaded) { apply(); return; }
    const t = setTimeout(apply, 1000);
    return () => clearTimeout(t);
  }, [status.isLoaded, status.currentIndex, playlist, wantPlay]);

  // the last track (or the sample) ended → stopped
  useEffect(() => {
    const sub = playlist.addListener('playlistStatusUpdate', (st) => {
      if ((st as { didJustFinish?: boolean }).didJustFinish) setWantPlay(false);
    });
    return () => sub.remove();
  }, [playlist]);

  // 5) chapter finished → the playlist moves on by itself; pause there if asked to
  useEffect(() => {
    const sub = playlist.addListener('trackChanged', ({ previousIndex, currentIndex }) => {
      if (currentIndex > previousIndex && stopAtEnd.current) {
        playlist.pause();
        setWantPlay(false);
        stopCb.current();
      }
    });
    return () => sub.remove();
  }, [playlist]);

  // 6) lock screen / notification controls while this book plays
  useEffect(() => {
    if (!data) return;
    try { playlist.setActiveForLockScreen(true, { title, artist, artworkUrl: artwork }); } catch {}
    return () => { try { playlist.clearLockScreenControls(); } catch {} };
  }, [data, playlist, title, artist, artwork]);

  // 7) signed URLs expire after a few hours: refresh before they do (keeps the position)
  useEffect(() => {
    if (!data) return;
    const ms = data.expiresAt - Date.now() - 5 * 60_000;
    if (ms <= 0) return;
    const t = setTimeout(() => setAttempt((n) => n + 1), Math.min(ms, 2 ** 31 - 1));
    return () => clearTimeout(t);
  }, [data]);

  // the media's own clock (not isLoaded, see above); while a seek is pending, the target
  const pos = data && !seeking ? (starts[status.currentIndex] ?? 0) + status.currentTime : heldPos;
  useEffect(() => { lastPos.current = pos; }, [pos]);

  const setPlaying = useCallback((on: boolean) => {
    setWantPlay(on);
    if (on) playlist.play(); else playlist.pause();
  }, [playlist]);

  const seek = useCallback((sec: number) => {
    const max = data ? (data.owned ? starts[starts.length - 1] + data.chapters[data.chapters.length - 1].sec : data.sampleSec ?? 0) : 0;
    const v = Math.max(0, Math.min(max, sec));
    lastPos.current = v;
    setHeldPos(v);
    const t = locateIn(starts, v);
    if (t.index === status.currentIndex && !pending.current) { playlist.seekTo(t.off).catch(() => {}); if (wantPlay) playlist.play(); return; }
    pending.current = t;
    setSeeking(true);
    playlist.skipTo(t.index);
  }, [data, starts, status.currentIndex, playlist, wantPlay]);

  const setSpeed = useCallback((x: number) => { setSpeedState(x); setRate(playlist, x); }, [playlist]);
  // a newly loaded track starts at 1×: re-apply the chosen speed
  useEffect(() => { if (status.isLoaded && status.playbackRate !== speed) setRate(playlist, speed); }, [status.isLoaded, status.currentIndex, speed, status.playbackRate, playlist]);

  return {
    pos,
    // real state; while loading or seeking, what the listener asked for
    playing: status.playing || (wantPlay && (!data || seeking) && !error),
    setPlaying,
    seek,
    speed,
    setSpeed,
    loading: !data && !error,
    error,
    sampleSec: data && !data.owned ? data.sampleSec : null,
    retry: () => { setError(null); setAttempt((n) => n + 1); },
  };
}

/** Picked once per build (API.mock is a constant), so hook order never changes. */
export const usePlaybackEngine: (a: EngineArgs) => Engine = API.mock ? useClockEngine : useServerEngine;
