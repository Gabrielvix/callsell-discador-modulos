import "./home.scss";
import { useState } from "react";
import { FiPhone } from "react-icons/fi";
import { VscHistory } from "react-icons/vsc";
import { FiSettings } from "react-icons/fi";
import { TiBackspaceOutline, TiBackspace } from "react-icons/ti";
import useFormatPhoneNumber from "./../../hooks/useFormatPhoneNumber";
import KeyPad from "../key-pad/KeyPad";

const Home = ({
  phoneNumber,
  setPhoneNumber,
  handleCall,
  setSeeLogs,
  audioInputs,
  audioOutputs,
  selectedInput,
  setSelectedInput,
  selectedOutput,
  setSelectedOutput,
  requestAudioPermission,
  audioPermissionStatus,
  audioPermissionMessage,
  autoAnswerEnabled,
  setAutoAnswerEnabled,
}) => {
  const [isHovered, setIsHovered] = useState(false);
  const [isAudioModalOpen, setIsAudioModalOpen] = useState(false);
  const formatPhoneNumber = useFormatPhoneNumber();
  const sanitizeDialString = (value) => (value || "").replace(/[^\d*#+]/g, "");
  const formattedPhoneNumber = formatPhoneNumber(phoneNumber);

  const getDynamicFontSize = (value) => {
    const size = 25 - Math.max(0, value.length - 9) * 0.75;
    return `${Math.max(18, Math.min(25, size))}px`;
  };

  return (
    <div className="mobile-container">
      <div className="header">
        <div className="logo">WebPhone</div>
        <div className="header-actions">
          <div className="settings-btn" onClick={() => setIsAudioModalOpen(true)}>
            <FiSettings />
          </div>
          <div
            className="history-btn"
            onClick={() => {
              setSeeLogs(true);
            }}
          >
            <VscHistory />
          </div>
        </div>
      </div>
      <div className="input-wrapper">
        <input
          type="text"
          value={formattedPhoneNumber}
          onChange={(e) => {
            setPhoneNumber(sanitizeDialString(e.target.value));
          }}
          placeholder="Phone number"
          className="phone-number-input"
          style={{ fontSize: getDynamicFontSize(formattedPhoneNumber) }}
        />
        {phoneNumber && (
          <div
            className="delete-btn"
            onMouseEnter={() => setIsHovered(true)}
            onMouseLeave={() => setIsHovered(false)}
            onClick={() => setPhoneNumber((prev) => prev.slice(0, -1).trim())}
          >
            {isHovered ? (
              <TiBackspace className="delete-icon" />
            ) : (
              <TiBackspaceOutline className="delete-icon" />
            )}
          </div>
        )}
      </div>

      <KeyPad setPhoneNumber={setPhoneNumber} />

      <button className="call-btn" onClick={handleCall}>
        <FiPhone className="call-icon" />
      </button>

      {isAudioModalOpen && (
        <div className="audio-modal-overlay">
          <div className="audio-modal">
            <h3>Configuracoes de audio</h3>
            <button className="permission-btn" onClick={requestAudioPermission}>
              Permitir uso do microfone
            </button>
            {audioPermissionStatus !== "idle" && (
              <p className="audio-message">{audioPermissionMessage}</p>
            )}

            <label htmlFor="audio-input-select">Entrada (microfone)</label>
            <select
              id="audio-input-select"
              value={selectedInput}
              onChange={(e) => setSelectedInput(e.target.value)}
            >
              {audioInputs.length === 0 ? (
                <option value="">Nenhum microfone encontrado</option>
              ) : (
                audioInputs.map((device, index) => (
                  <option key={device.deviceId || index} value={device.deviceId}>
                    {device.label || `Microfone ${index + 1}`}
                  </option>
                ))
              )}
            </select>

            <label htmlFor="audio-output-select">Saida (alto-falante/fone)</label>
            <select
              id="audio-output-select"
              value={selectedOutput}
              onChange={(e) => setSelectedOutput(e.target.value)}
            >
              {audioOutputs.length === 0 ? (
                <option value="">Nenhuma saida encontrada</option>
              ) : (
                audioOutputs.map((device, index) => (
                  <option key={device.deviceId || index} value={device.deviceId}>
                    {device.label || `Saida ${index + 1}`}
                  </option>
                ))
              )}
            </select>
            <label className="toggle-label" htmlFor="auto-answer-toggle">
              <span>Auto atendimento</span>
              <input
                id="auto-answer-toggle"
                type="checkbox"
                checked={autoAnswerEnabled}
                onChange={(e) => setAutoAnswerEnabled(e.target.checked)}
              />
            </label>
            <p className="audio-message">
              Quando ativo, o webphone emite um beep curto e atende automaticamente chamadas recebidas.
            </p>

            <button
              className="close-modal-btn"
              onClick={() => setIsAudioModalOpen(false)}
            >
              Fechar
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

export default Home;
