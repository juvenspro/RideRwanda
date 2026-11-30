import '@fontsource-variable/inter/wght.css';
import React, {useState,useEffect} from 'react';
import {createRoot} from 'react-dom/client';
import {ArrowUpRight, ArrowRight, CarFront, MapPin, Flag, CalendarDays, Route, Ticket, ShieldCheck, ChevronRight, Menu} from 'lucide-react';
import {Booking, MyTrip, Login, Dashboard} from './screens.jsx';
import './style.css';

export const brand = 'IS Transport';
function Home(){
  return <>
    <section className="hero">
      <div className="hero-copy"><div className="eyebrow"><MapPin size={16}/> TAXI BOOKING IN RWANDA</div><h1>Your next ride<br/> starts here.</h1><p>Request a taxi for now or schedule a pickup. Follow your booking from confirmation to arrival.</p><div className="actions"><a className="button" href="#book">Book your trip <ArrowRight size={19}/></a><a className="button outline" href="#trip">Find my trip <ArrowUpRight size={18}/></a></div></div>
      <div className="hero-art" aria-hidden="true"><div className="street street-one"/><div className="street street-two"/><div className="street street-three"/><div className="street street-four"/><div className="route-line"/><div className="map-label pickup"><MapPin size={22}/> Pickup</div><div className="map-car"><CarFront size={30}/></div><div className="map-label destination"><Flag size={20}/> Destination</div></div>
    </section>
    <section className="content steps"><h2>How it works</h2><div className="three">
    {[[CalendarDays,'Request a ride','Tell us where to pick you up and when you need the taxi.'],[Ticket,'Get your booking code','Use your code and phone number to check your trip.'],[CarFront,'Meet your driver','See who’s coming and check the car’s plate before you get in.']].map(([Icon,title,body])=><article key={title}><span className="icon-box"><Icon size={23}/></span><h3>{title}</h3><p>{body}</p></article>)}
    </div></section>
  </>;
}
function About(){return <section className="content narrow"><div className="eyebrow"><Route size={18}/> ABOUT US</div><h1>About IS Transport</h1><p>IS Transport connects passengers with taxis through a staffed dispatch service. Request your pickup location, destination and preferred time. Once a driver accepts your trip, My Trip shows the vehicle and the driver’s arrival updates.</p><div className="notice"><ShieldCheck size={24}/><p>Agree on the fare with your driver before departure. You can find your driver’s contact details on My Trip once the booking is confirmed.</p></div><a className="button" href="#book">Book your trip <ChevronRight size={18}/></a></section>;}
function App(){
  const [page,setPage]=useState(location.hash.slice(1)||'home');
  const [menu,setMenu]=useState(false);
  const [booking,setBooking]=useState(null);
  useEffect(()=>{const next=()=>{setPage(location.hash.slice(1)||'home');setMenu(false);window.scrollTo(0,0);}; window.addEventListener('hashchange',next);return()=>window.removeEventListener('hashchange',next);},[]);
  const links=[['home','Home'],['about','About us'],['book','Book your trip'],['trip','My Trip']];
  return <><header><div className="nav-shell"><a className="logo" href="#home"><span><CarFront size={23}/></span>{brand}</a><button className="menu-toggle" aria-label="Toggle navigation" aria-expanded={menu} onClick={()=>setMenu(!menu)}><Menu size={23}/></button><nav className={menu?'open':''} aria-label="Main navigation">{links.map(([id,label])=><a key={id} href={'#'+id} aria-current={page===id?'page':undefined} onClick={()=>setMenu(false)}>{label}</a>)}<a className="staff-link" href="#staff">Staff portal <ArrowUpRight size={15}/></a></nav></div></header><main>{({home:<Home/>,about:<About/>,book:<Booking onBooked={setBooking}/>,trip:<MyTrip seed={booking}/>,staff:<Login/>,dashboard:<Dashboard/>})[page]||<Home/>}</main><footer><div><strong>{brand}</strong><a href="#about">About us</a><a href="#trip">My Trip</a><a href="#staff">Staff portal</a></div></footer></>;
}
createRoot(document.getElementById('root')).render(<App/>);
