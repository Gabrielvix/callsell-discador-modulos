import "./call-screen.scss";
import { BsPersonFill, BsMicMute } from "react-icons/bs";
import { IoIosKeypad } from "react-icons/io";
import {
  IoCloseCircleOutline,
  IoCloseCircle,
  IoVolumeMuteSharp,
} from "react-icons/io5";
import { ImPhoneHangUp } from "react-icons/im";
import useFormatPhoneNumber from "./../../hooks/useFormatPhoneNumber";
import { useState } from "react";
import KeyPad from "./../key-pad/KeyPad";

const CallScreen = ({
  phoneNumber,
  session,
  speakerOff,
  setSpeakerOff,
  seconds,
  minutes,
  isRunning,
  transferCall,
  transferMessage,
  isIncoming,
  answerIncomingCall,
  rejectIncomingCall,
}) => {
  const [currNum, setCurrNum] = useState("");
  const [isHovered, setIsHovered] = useState(false);
  const [showKeyPad, setShowKeyPad] = useState(false);
  const [muted, setMuted] = useState(false);
  const [showTransfer, setShowTransfer] = useState(false);
  const [transferTarget, setTransferTarget] = useState("");

  const formatPhoneNumber = useFormatPhoneNumber();
  return (
    <div className="call-container">
      <div className="call-top">
        <div className="avatar">
          <BsPersonFill className="person-icon" />
        </div>
        <div className="phone-number">{formatPhoneNumber(phoneNumber)}</div>
        {isIncoming ? (
          <span className="status incoming-status">Incoming call...</span>
        ) : !isRunning ? (
          <span className="status">Calling...</span>
        ) : (
          <span className="status">{minutes + " : " + seconds}</span>
        )}
      </div>
      <div className="call-bottom">
        {isIncoming ? (
          <div className="incoming-actions">
            <button className="answer-btn" onClick={answerIncomingCall}>
              Atender
            </button>
            <button className="reject-btn" onClick={rejectIncomingCall}>
              Recusar
            </button>
          </div>
        ) : !showKeyPad && !showTransfer ? (
          <div className="actions">
            <span
              className={speakerOff ? "actions-item active" : "actions-item"}
              onClick={() => {
                setSpeakerOff(!speakerOff);
              }}
            >
              <IoVolumeMuteSharp className="actions-icon" />
            </span>
            <span
              className={muted ? "actions-item active" : "actions-item"}
              onClick={() => {
                muted ? session.unmute() : session.mute();
                setMuted(!muted);
              }}
            >
              <BsMicMute className="actions-icon" />
            </span>
            <span
              className="actions-item"
              onClick={() => {
                setShowKeyPad(true);
              }}
            >
              <IoIosKeypad className="actions-icon" />
            </span>
            <span
              className="actions-item transfer"
              onClick={() => {
                setShowTransfer(true);
              }}
            >
              Tx
            </span>
          </div>
        ) : showKeyPad ? (
          <div className="keypad">
            <div className="phone-number">{currNum}</div>
            <KeyPad setPhoneNumber={setCurrNum} />
            <div
              className="close-icon"
              onMouseEnter={() => setIsHovered(true)}
              onMouseLeave={() => {
                setIsHovered(false);
              }}
              onClick={() => {
                setCurrNum("");
                setShowKeyPad(false);
              }}
            >
              {isHovered ? <IoCloseCircle /> : <IoCloseCircleOutline />}
            </div>
          </div>
        ) : (
          <div className="transfer-box">
            <input
              type="text"
              value={transferTarget}
              onChange={(e) => setTransferTarget(e.target.value)}
              placeholder="Ramal ou numero SIP"
            />
            <div className="transfer-actions">
              <button
                className="transfer-submit"
                onClick={() => transferCall(transferTarget)}
              >
                Transferir
              </button>
              <button
                className="transfer-cancel"
                onClick={() => {
                  setShowTransfer(false);
                  setTransferTarget("");
                }}
              >
                Fechar
              </button>
            </div>
            {transferMessage ? (
              <span className="transfer-message">{transferMessage}</span>
            ) : null}
          </div>
        )}
        {!isIncoming ? (
          <button
            className="cancel"
            onClick={() => {
              session.terminate();
            }}
          >
            <ImPhoneHangUp className="cancle-icon" />
          </button>
        ) : null}
      </div>
    </div>
  );
};

export default CallScreen;
