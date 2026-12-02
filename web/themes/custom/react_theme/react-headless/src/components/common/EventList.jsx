import React, { useState, useEffect } from "react";
import { getEventList } from "../../api/client";
import "../../css/index.css";
import { useTranslation } from "react-i18next";
import ErrorState from "./ErrorState";

const stripHtml = (html) => {
  if (!html) return "";
  if (typeof window === "undefined") return html.replace(/<[^>]*>?/gm, "");
  const doc = new DOMParser().parseFromString(html, "text/html");
  return doc.body.textContent || "";
};

/** Parse "YYYY-MM-DD" as a local date (avoids the UTC shift of new Date("YYYY-MM-DD")). */
const parseEventDate = (value) => {
  if (!value) return null;
  const dateOnly = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  const date = dateOnly
    ? new Date(
        Number(dateOnly[1]),
        Number(dateOnly[2]) - 1,
        Number(dateOnly[3]),
      )
    : new Date(value);
  return Number.isNaN(date.getTime()) ? null : date;
};

export default function EventList() {
  const { t } = useTranslation();
  const [events, setEvents] = useState([]);
  const [loading, setLoading] = useState(true);
  const [currentIndex, setCurrentIndex] = useState(0);
  const [error, setError] = useState(null);

  useEffect(() => {
    setLoading(true);
    setError(null);
    getEventList()
      .then((response) => setEvents(response.data?.result || []))
      .catch((err) => {
        console.error("Error fetching events:", err);
        setError(err);
      })
      .finally(() => setLoading(false));
  }, []);

  const handlePrev = () => {
    setCurrentIndex((prevIndex) =>
      prevIndex === 0 ? events.length - 1 : prevIndex - 1,
    );
  };

  const handleNext = () => {
    setCurrentIndex((prevIndex) => (prevIndex + 1) % events.length);
  };

  if (loading)
    return (
      <div className="events-container">
        <p>{t("common.loading")}</p>
      </div>
    );
  if (error) {
    return (
      <div className="events-container">
        <ErrorState message={t("backend.eventsError")} compact />
      </div>
    );
  }
  if (!events.length) return null;

  return (
    <div className="events-container">
      <h2>{t("client.eventListTitle")}</h2>

      <div className="slider-wrapper">
        <button
          className="nav-btn prev-btn"
          onClick={handlePrev}
          aria-label="Previous Slide"
        >
          &#10094;
        </button>

        <div className="slider-track-container">
          <div
            className="slider-track"
            style={{ transform: `translateX(-${currentIndex * 100}%)` }}
          >
            {events.map((event) => {
              const date = parseEventDate(event.event_date);
              return (
                <div key={event.id} className="event-item">
                  <div className="event-wrapper">
                    <h3>{event.title}</h3>
                    <div className="event-details">
                      <div className="event-content">
                        <p>{stripHtml(event.description)}</p>
                        <div className="event-meta">
                          <p>{event.location}</p>
                          <p>
                            <span>Max attendees:</span> {event.max_attendees}
                          </p>
                          <p>
                            <span>By</span> {event.author}
                          </p>
                        </div>
                      </div>
                      {date && (
                        <div
                          className="event-date-badge"
                          aria-label={event.event_date}
                        >
                          <span className="event-date-day">
                            {date.getDate()}
                          </span>
                          <span className="event-date-month">
                            {date.toLocaleDateString(undefined, {
                              month: "short",
                            })}
                          </span>
                          <span className="event-date-year">
                            {date.getFullYear()}
                          </span>
                        </div>
                      )}
                    </div>
                  </div>
                </div>
              );
            })}
          </div>
        </div>

        <button
          className="nav-btn next-btn"
          onClick={handleNext}
          aria-label="Next Slide"
        >
          &#10095;
        </button>
      </div>

      <div className="t-dots-container">
        {events.map((_, index) => (
          <button
            key={index}
            className={`t-dot ${index === currentIndex ? "active" : ""}`}
            onClick={() => setCurrentIndex(index)}
            aria-label={`Go to slide ${index + 1}`}
          />
        ))}
      </div>
    </div>
  );
}
