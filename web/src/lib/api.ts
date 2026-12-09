// Nginx on EthioDeploy does not rewrite nested paths to PHP front controllers.
// Pass the API route as a query parameter to the real PHP entry point instead.
const API = import.meta.env.VITE_API_BASE || '/api/v1/index.php?route=';
export type Role = 'donor'|'recipient'|'admin';
export type User = {id:number;role:Role;name:string;email:string;verified?:boolean;active?:boolean};
export type Donation = {id:number;title:string;description:string;donor:string;address:string;category:string;quantity:number|string|null;unit:string;diet:string;storage:string;pickup_start:string;pickup_end:string;expires_at:string|null;status:string;score?:number;distance_km?:number;ml_probability?:number|null;score_breakdown?:any;scheduled_at?:string|null;latitude?:number|null;longitude?:number|null};
export type Notice = {id:number;type:string;message:string;link:string|null;is_read:number;created_at:string};
export function getToken(){return localStorage.getItem('cp_token')||''}
export async function request<T=any>(path:string, options:RequestInit={}):Promise<T>{
 const res=await fetch(`${API}${path}`,{...options,headers:{'Content-Type':'application/json',...(getToken()?{Authorization:`Bearer ${getToken()}`} : {}),...(options.headers||{})}});
 const data=await res.json().catch(()=>({error:'Unable to read server response'}));
 if(!res.ok)throw new Error(data.error||`Request failed (${res.status})`);return data as T;
}
export async function login(identifier:string,password:string,role:Role){const body:any={password,role,device:'Community Plate web'};body[role==='admin'?'username':'email']=identifier;const data=await request<{token:string;user:{id:number;role:Role}}>('/auth/login',{method:'POST',body:JSON.stringify(body)});localStorage.setItem('cp_token',data.token);return data;}
export async function me(){return request<{user:User}>('/auth/me')}
export async function donations(){return request<{data:Donation[]}>('/donations')}
