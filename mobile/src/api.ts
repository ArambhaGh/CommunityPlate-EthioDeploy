import * as SecureStore from 'expo-secure-store';
// Set EXPO_PUBLIC_API_BASE to https://YOUR-DOMAIN/api/v1/index.php?route=
// for EthioDeploy. The mobile app must use the deployed HTTPS origin.
export const API_BASE = process.env.EXPO_PUBLIC_API_BASE || 'https://YOUR-DOMAIN/api/v1/index.php?route=';
export async function api<T=any>(path:string, options:RequestInit={}){
 const token=await SecureStore.getItemAsync('cp_token');
 const res=await fetch(`${API_BASE}${path}`,{...options,headers:{'Content-Type':'application/json',...(token?{Authorization:`Bearer ${token}`} : {}),...(options.headers||{})}});
 const data=await res.json().catch(()=>({error:'Server response was not JSON'}));
 if(!res.ok)throw new Error(data.error||`Request failed (${res.status})`);return data as T;
}
export async function signIn(identifier:string,password:string,role:'donor'|'recipient'|'admin'){
 const body:any={password,role,device:'Community Plate mobile'};body[role==='admin'?'username':'email']=identifier;
 const result=await api<{token:string;user:{id:number;role:string}}>('/auth/login',{method:'POST',body:JSON.stringify(body)});
 await SecureStore.setItemAsync('cp_token',result.token);return result;
}
export async function signOut(){try{await api('/auth/logout',{method:'POST'})}finally{await SecureStore.deleteItemAsync('cp_token')}}
export async function currentUser(){return api<{user:{id:number;role:'donor'|'recipient'|'admin';name:string;email:string}}>('/auth/me')}
