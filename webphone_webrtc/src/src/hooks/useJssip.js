import { useContext, useEffect, useState, useRef, useCallback } from "react";
import HistoryContext from "../context/HistoryContext";
import { useStopwatch } from "react-timer-hook";
import JsSIP from "jssip";

const useJssip = () => {
  const audioRef = useRef();
  const ringtoneTimerRef = useRef(null);
  const ringtonePulseTimersRef = useRef([]);
  const audioContextRef = useRef(null);
  const selectedInputRef = useRef("");
  const selectedOutputRef = useRef("");
  const autoAnswerEnabledRef = useRef(false);
  const sipRealmRef = useRef("");
  const uaRef = useRef(null);
  const { setHistory } = useContext(HistoryContext);
  const [phoneNumber, setPhoneNumber] = useState("");
  const [ua, setUa] = useState(null);
  const [session, setSession] = useState(null);
  const [speakerOff, setSpeakerOff] = useState(false);
  const [status, setStatus] = useState("start");
  const [audioInputs, setAudioInputs] = useState([]);
  const [audioOutputs, setAudioOutputs] = useState([]);
  const [selectedInput, setSelectedInput] = useState("");
  const [selectedOutput, setSelectedOutput] = useState("");
  const [audioPermissionStatus, setAudioPermissionStatus] = useState("idle");
  const [audioPermissionMessage, setAudioPermissionMessage] = useState("");
  const [autoAnswerEnabled, setAutoAnswerEnabled] = useState(() => {
    if (typeof window === "undefined") return false;
    return window.localStorage.getItem("webphone-auto-answer") === "true";
  });
  const [sipRealm, setSipRealm] = useState("");
  const [transferMessage, setTransferMessage] = useState("");
  const { seconds, minutes, isRunning, pause, reset } = useStopwatch({
    autoStart: false,
  });

  const sanitizeDialString = useCallback(
    (value) => (value || "").replace(/[^\d*#+]/g, ""),
    []
  );

  const stopRingtone = useCallback(() => {
    if (ringtoneTimerRef.current) {
      clearInterval(ringtoneTimerRef.current);
      ringtoneTimerRef.current = null;
    }
    if (ringtonePulseTimersRef.current.length > 0) {
      ringtonePulseTimersRef.current.forEach((timerId) => clearTimeout(timerId));
      ringtonePulseTimersRef.current = [];
    }
  }, []);

  const unlockAudioContext = useCallback(() => {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;

    if (!audioContextRef.current) {
      audioContextRef.current = new AudioCtx();
    }
    const ctx = audioContextRef.current;

    if (ctx.state === "suspended") {
      ctx.resume().catch(() => {});
    }

    // Pequeno warm-up após gesto do usuário para liberar áudio.
    try {
      const oscillator = ctx.createOscillator();
      const gain = ctx.createGain();
      gain.gain.value = 0.00001;
      oscillator.connect(gain);
      gain.connect(ctx.destination);
      oscillator.start();
      oscillator.stop(ctx.currentTime + 0.01);
    } catch (error) {
      console.error(error);
    }
  }, []);

  const playRingtoneTone = useCallback((frequency, durationSeconds, gainValue) => {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;

    if (!audioContextRef.current) {
      audioContextRef.current = new AudioCtx();
    }
    const ctx = audioContextRef.current;
    if (ctx.state !== "running") return;

    const oscillator = ctx.createOscillator();
    const gain = ctx.createGain();
    oscillator.type = "sine";
    oscillator.frequency.value = frequency;
    gain.gain.value = gainValue;
    oscillator.connect(gain);
    gain.connect(ctx.destination);
    oscillator.start();
    oscillator.stop(ctx.currentTime + durationSeconds);
  }, []);

  const playRingtonePattern = useCallback(() => {
    playRingtoneTone(880, 0.22, 0.12);
    const t1 = setTimeout(() => playRingtoneTone(760, 0.22, 0.12), 300);
    const t2 = setTimeout(() => playRingtoneTone(880, 0.22, 0.12), 1000);
    const t3 = setTimeout(() => playRingtoneTone(760, 0.22, 0.12), 1300);
    ringtonePulseTimersRef.current.push(t1, t2, t3);
  }, [playRingtoneTone]);

  const playIncomingBeep = useCallback(() => {
    const beepDurationMs = 140;
    playRingtoneTone(980, 0.12, 0.08);
    return beepDurationMs;
  }, [playRingtoneTone]);

  const startRingtone = useCallback(() => {
    if (ringtoneTimerRef.current) return;
    playRingtonePattern();
    ringtoneTimerRef.current = setInterval(playRingtonePattern, 2600);
  }, [playRingtonePattern]);

  const getIncomingNumber = useCallback((incomingSession) => {
    const uriUser =
      incomingSession &&
      incomingSession.remote_identity &&
      incomingSession.remote_identity.uri &&
      incomingSession.remote_identity.uri.user;
    return sanitizeDialString(uriUser || "");
  }, [sanitizeDialString]);

  const attachRemoteAudio = useCallback(
    (rtcSession) => {
      if (!rtcSession || !rtcSession.connection || !audioRef.current) return;
      const pc = rtcSession.connection;
      const outputDevice = selectedOutputRef.current;

      const applyStream = (stream) => {
        if (!stream || !audioRef.current) return;
        audioRef.current.srcObject = stream;
        audioRef.current.muted = false;
        audioRef.current.volume = 1;
        if (outputDevice && audioRef.current.setSinkId) {
          audioRef.current.setSinkId(outputDevice).catch(() => {});
        }
        audioRef.current.onloadedmetadata = () => {
          audioRef.current.play().catch(() => {});
        };
        audioRef.current.play().catch(() => {});
      };

      if (pc.getReceivers) {
        const remoteTracks = pc
          .getReceivers()
          .map((receiver) => receiver.track)
          .filter((track) => track && track.kind === "audio");
        if (remoteTracks.length > 0) {
          applyStream(new MediaStream(remoteTracks));
        }
      }

      pc.addEventListener("track", (event) => {
        if (event.streams && event.streams[0]) {
          applyStream(event.streams[0]);
          return;
        }
        if (event.track && event.track.kind === "audio") {
          applyStream(new MediaStream([event.track]));
        }
      });

      pc.addEventListener("addstream", (event) => {
        applyStream(event.stream);
      });

      if (pc.getRemoteStreams) {
        const remoteStreams = pc.getRemoteStreams();
        if (remoteStreams && remoteStreams[0]) {
          applyStream(remoteStreams[0]);
        }
      }
    },
    [audioRef]
  );

  var eventHandlers = {
    failed: function () {
      stopRingtone();
      setStatus("fail");
      setPhoneNumber("");
      setHistory((prev) => [
        ...prev.slice(0, -1),
        { ...prev[prev.length - 1], status: "Fail", start: 0, end: 0 },
      ]);
    },

    ended: function () {
      stopRingtone();
      setHistory((prev) => [
        ...prev.slice(0, -1),
        { ...prev[prev.length - 1], end: new Date().getTime() },
      ]);

      pause();
      setStatus("start");
      setPhoneNumber("");
    },

    confirmed: function () {
      stopRingtone();
      setStatus("calling");
      reset();
      setHistory((prev) => [
        ...prev.slice(0, -1),
        {
          ...prev[prev.length - 1],
          status: "Success",
          start: new Date().getTime(),
        },
      ]);
    },
  };

  var options = {
    eventHandlers: eventHandlers,
    mediaConstraints: selectedInput
      ? { audio: { deviceId: { exact: selectedInput } } }
      : { audio: true },
  };

  const loadAudioDevices = useCallback(async () => {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
      setAudioPermissionMessage("Navegador sem suporte para dispositivos de audio");
      return;
    }

    const devices = await navigator.mediaDevices.enumerateDevices();
    const inputs = devices.filter((device) => device.kind === "audioinput");
    const outputs = devices.filter((device) => device.kind === "audiooutput");

    setAudioInputs(inputs);
    setAudioOutputs(outputs);

    if (!selectedInput && inputs.length > 0) {
      setSelectedInput(inputs[0].deviceId);
    }
    if (!selectedOutput && outputs.length > 0) {
      setSelectedOutput(outputs[0].deviceId);
    }
  }, [selectedInput, selectedOutput]);

  const requestAudioPermission = async () => {
    unlockAudioContext();
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      setAudioPermissionStatus("error");
      setAudioPermissionMessage("Navegador sem suporte para permissao de audio");
      return;
    }

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      stream.getTracks().forEach((track) => track.stop());
      setAudioPermissionStatus("granted");
      setAudioPermissionMessage("Permissao de microfone concedida");
      await loadAudioDevices();
    } catch (error) {
      console.error(error);
      setAudioPermissionStatus("error");
      setAudioPermissionMessage("Nao foi possivel acessar o microfone");
    }
  };

  const acceptCallSession = useCallback(
    (incomingSession) => {
      if (!incomingSession) return;
      const inputDevice = selectedInputRef.current;
      const outputDevice = selectedOutputRef.current;
      unlockAudioContext();
      stopRingtone();
      setSpeakerOff(false);
      try {
        incomingSession.answer({
          mediaConstraints: inputDevice
            ? { audio: { deviceId: { exact: inputDevice } } }
            : { audio: true },
        });
        [120, 350, 800, 1500].forEach((delay) => {
          setTimeout(() => {
            attachRemoteAudio(incomingSession);
            if (audioRef.current) {
              if (outputDevice && audioRef.current.setSinkId) {
                audioRef.current.setSinkId(outputDevice).catch(() => {});
              }
              audioRef.current.play().catch(() => {});
            }
          }, delay);
        });
        setStatus("calling");
      } catch (error) {
        console.error(error);
        setAudioPermissionMessage("Falha ao atender chamada");
      }
    },
    [attachRemoteAudio, stopRingtone, unlockAudioContext]
  );

  useEffect(() => {
    selectedInputRef.current = selectedInput;
  }, [selectedInput]);

  useEffect(() => {
    selectedOutputRef.current = selectedOutput;
  }, [selectedOutput]);

  useEffect(() => {
    autoAnswerEnabledRef.current = autoAnswerEnabled;
  }, [autoAnswerEnabled]);

  useEffect(() => {
    sipRealmRef.current = sipRealm;
  }, [sipRealm]);

  const acceptCallSessionRef = useRef(acceptCallSession);
  const attachRemoteAudioRef = useRef(attachRemoteAudio);
  const getIncomingNumberRef = useRef(getIncomingNumber);
  const playIncomingBeepRef = useRef(playIncomingBeep);
  const startRingtoneRef = useRef(startRingtone);
  const stopRingtoneRef = useRef(stopRingtone);

  useEffect(() => {
    acceptCallSessionRef.current = acceptCallSession;
  }, [acceptCallSession]);

  useEffect(() => {
    attachRemoteAudioRef.current = attachRemoteAudio;
  }, [attachRemoteAudio]);

  useEffect(() => {
    getIncomingNumberRef.current = getIncomingNumber;
  }, [getIncomingNumber]);

  useEffect(() => {
    playIncomingBeepRef.current = playIncomingBeep;
  }, [playIncomingBeep]);

  useEffect(() => {
    startRingtoneRef.current = startRingtone;
  }, [startRingtone]);

  useEffect(() => {
    stopRingtoneRef.current = stopRingtone;
  }, [stopRingtone]);

  useEffect(() => {
    window.localStorage.setItem("webphone-auto-answer", autoAnswerEnabled ? "true" : "false");
  }, [autoAnswerEnabled]);

  useEffect(() => {
    let mounted = true;

    const start = async () => {
      try {
        const response = await fetch(
          "/index.php?menu=agent_console&rawmode=yes&action=webphoneConfig",
          { method: "GET", credentials: "include" }
        );
        const payload = await response.json();
        if (!mounted || !payload.status || !payload.config) {
          setStatus("fail");
          return;
        }

        const { extension, realm, password, displayName, websocketUrl } =
          payload.config;
        setSipRealm(realm);
        sipRealmRef.current = realm;
        const socket = new JsSIP.WebSocketInterface(websocketUrl);
        const configuration = {
          sockets: [socket],
          session_timers: false,
          connection_recovery_min_interval: 2,
          connection_recovery_max_interval: 30,
          register_expires: 600,
          uri: `sip:${extension}@${realm}`,
          authorization_user: extension,
          password,
          display_name: displayName || extension,
          realm,
        };

        const localUa = new JsSIP.UA(configuration);
        uaRef.current = localUa;
        localUa.start();
        localUa.on("newRTCSession", function (e) {
          setSession(e.session);
          attachRemoteAudioRef.current(e.session);
          e.session.on("accepted", function () {
            stopRingtoneRef.current();
            setStatus("calling");
            if (audioRef.current) {
              audioRef.current.play().catch(() => {});
            }
          });
          e.session.on("failed", function () {
            stopRingtoneRef.current();
            setStatus("start");
          });
          e.session.on("ended", function () {
            stopRingtoneRef.current();
            setStatus("start");
          });

          if (e.originator === "remote") {
            const incomingNumber = getIncomingNumberRef.current(e.session);
            if (incomingNumber) setPhoneNumber(incomingNumber);
            if (autoAnswerEnabledRef.current) {
              const beepDurationMs = playIncomingBeepRef.current();
              setStatus("incoming");
              setTimeout(() => {
                acceptCallSessionRef.current(e.session);
              }, beepDurationMs + 220);
            } else {
              setStatus("incoming");
              startRingtoneRef.current();
            }
          }
        });

        setUa(localUa);
      } catch (e) {
        console.error(e);
        setStatus("fail");
      }
    };

    start();

    return () => {
      mounted = false;
      stopRingtoneRef.current();
      if (uaRef.current) {
        uaRef.current.stop();
        uaRef.current = null;
      }
    };
  }, []);

  useEffect(() => {
    loadAudioDevices().catch(() => {});

    if (navigator.mediaDevices && navigator.mediaDevices.addEventListener) {
      navigator.mediaDevices.addEventListener("devicechange", loadAudioDevices);
      return () => {
        navigator.mediaDevices.removeEventListener(
          "devicechange",
          loadAudioDevices
        );
      };
    }
  }, [loadAudioDevices]);

  useEffect(() => {
    const unlock = () => unlockAudioContext();
    window.addEventListener("pointerdown", unlock);
    window.addEventListener("keydown", unlock);
    window.addEventListener("touchstart", unlock, { passive: true });

    return () => {
      window.removeEventListener("pointerdown", unlock);
      window.removeEventListener("keydown", unlock);
      window.removeEventListener("touchstart", unlock);
    };
  }, [unlockAudioContext]);

  useEffect(() => {
    const audioElement = audioRef.current;
    if (!audioElement || !selectedOutput) return;
    if (!audioElement.setSinkId) return;

    audioElement.setSinkId(selectedOutput).catch((error) => {
      console.error(error);
      setAudioPermissionMessage("Nao foi possivel aplicar a saida de audio");
    });
  }, [selectedOutput]);

  const handleCall = () => {
    unlockAudioContext();
    stopRingtone();
    setSpeakerOff(false);
    const target = sanitizeDialString(phoneNumber);
    if (target && ua) {
      setHistory((prev) => [
        ...prev,
        {
          startTime: new Date(),
          phoneNumber: target,
        },
      ]);
      ua.call(target, options);
      setStatus("calling");
    }
  };

  const answerIncomingCall = () => {
    acceptCallSession(session);
  };

  const rejectIncomingCall = () => {
    if (!session) return;
    stopRingtone();
    session.terminate();
    setStatus("start");
  };

  const transferCall = (target) => {
    if (!session || !target) {
      setTransferMessage("Informe um ramal/numero para transferir");
      return;
    }

    const rawTarget = (target || "").trim();
    if (!/^sip:/i.test(rawTarget) && !sanitizeDialString(rawTarget)) {
      setTransferMessage("Destino de transferencia invalido");
      return;
    }
    const referTarget = /^sip:/i.test(rawTarget)
      ? rawTarget.replace(/\s+/g, "")
      : `sip:${sanitizeDialString(rawTarget)}@${sipRealmRef.current}`;

    try {
      session.refer(referTarget);
      setTransferMessage("Transferencia enviada");
    } catch (error) {
      console.error(error);
      setTransferMessage("Falha ao transferir chamada");
    }
  };

  return [
    seconds,
    minutes,
    status,
    phoneNumber,
    setPhoneNumber,
    handleCall,
    session,
    speakerOff,
    setSpeakerOff,
    isRunning,
    audioRef,
    audioInputs,
    audioOutputs,
    selectedInput,
    setSelectedInput,
    selectedOutput,
    setSelectedOutput,
    requestAudioPermission,
    audioPermissionStatus,
    audioPermissionMessage,
    transferCall,
    transferMessage,
    answerIncomingCall,
    rejectIncomingCall,
    autoAnswerEnabled,
    setAutoAnswerEnabled,
  ];
};

export default useJssip;
